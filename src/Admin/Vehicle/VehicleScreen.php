<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Vehicle;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Admin\Vehicle\View\VehicleFormView;
use AutoWashManager\Admin\Vehicle\View\VehicleListView;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\VehicleId;

/**
 * Renders the vehicle screens.
 *
 * Reads only, exactly as every other screen does: every write arrives at
 * admin-post.php. It still checks the capability, because a menu callback is
 * reachable by URL even when the entry is hidden.
 *
 * THREE APPLICATION SERVICES, WHICH IS ONE MORE THAN ANY OTHER SCREEN, and each
 * earns its place. VehicleService answers everything about vehicles;
 * BranchService supplies the branch this screen is about and the switcher above
 * it; CustomerService supplies owner names — for the picker on the create form,
 * for the owner column on the list, and for the "vehicles of X" heading when the
 * list is filtered. A vehicle references its owner by id and can never load
 * them, so somebody has to resolve those ids, and doing it through the approved
 * read API is what keeps a repository out of Presentation.
 *
 * TWO SCOPE AXES, WHICH NO OTHER SCREEN HAS. Vehicles are scoped by branch like
 * everything else, and optionally by owner: `&customer=N` narrows the list to one
 * customer's cars through listForCustomer(). Both survive searching and paging.
 *
 * SEARCH BEHAVES EXACTLY AS IT DOES FOR CUSTOMERS — the term arrives as `s`, and
 * an empty term falls back to the full list rather than searching for nothing.
 * When an owner filter is also active the filter wins, because "this customer's
 * cars" is the narrower question and searching within one customer's two vehicles
 * is not a question anyone asks.
 */
final class VehicleScreen
{
    public const SLUG = 'autowash-vehicles';

    private const PER_PAGE = 20;

    /**
     * How many customers the owner picker offers. A branch with more clients than
     * this is past the point where a <select> is the right control at all; the
     * ordinary route to this form is from a customer's own row, which carries the
     * owner in the URL and needs no picker.
     */
    private const OWNER_CHOICES = 200;

    public function __construct(
        private readonly VehicleService $vehicles,
        private readonly BranchService $branches,
        private readonly CustomerService $customers,
        private readonly VehicleListView $listView,
        private readonly VehicleFormView $formView,
        private readonly FlashNotices $notices,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_VEHICLES)) {
            wp_die(
                esc_html__('You do not have permission to manage vehicles.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        $this->renderNotices();

        $branch = $this->currentBranch();

        if (null === $branch) {
            $this->listView->renderNoBranches();

            return;
        }

        // Read-only navigation; nonces protect state changes, and requiring one
        // to view a list would break bookmarking without preventing anything.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash((string) $_GET['action'])) : 'list';

        match ($action) {
            'new'   => $this->renderCreate($branch),
            'edit'  => $this->renderEdit($branch),
            default => $this->renderList($branch),
        };
    }

    private function renderList(Branch $branch): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $branchId   = $branch->requireId();
        $pagination = Pagination::of(self::PER_PAGE, $page);
        $term       = $this->searchTerm();
        $ownerId    = $this->requestedCustomerId();
        $owner      = null === $ownerId ? null : $this->findCustomer($ownerId);

        if (null !== $ownerId && null !== $owner) {
            // The narrower question wins: one customer's cars, unsearched. Both
            // are checked because a `customer` argument naming somebody who no
            // longer exists should show the whole branch, not an empty filter.
            $vehicles = $this->vehicles->listForCustomer($branchId, $ownerId, $pagination);
        } elseif ('' === $term) {
            $vehicles = $this->vehicles->list($branchId, $pagination);
        } else {
            $vehicles = $this->vehicles->search($branchId, $term, $pagination);
        }

        $this->listView->render(
            $branch,
            $vehicles,
            $this->branchOptions(),
            $this->ownerNames($branchId),
            $term,
            $owner
        );
    }

    private function renderCreate(Branch $branch): void
    {
        $branchId = $branch->requireId();
        $ownerId  = $this->requestedCustomerId();

        $this->formView->render(
            $branch,
            null,
            $this->ownerChoices($branchId),
            null === $ownerId ? null : $this->findCustomer($ownerId)
        );
    }

    private function renderEdit(Branch $branch): void
    {
        $vehicleId = $this->requestedVehicleId();

        if (null === $vehicleId) {
            $this->renderList($branch);

            return;
        }

        try {
            $vehicle = $this->vehicles->get($vehicleId);
        } catch (VehicleNotFoundException) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('That vehicle no longer exists.', 'autowash-manager')
            );

            $this->renderList($branch);

            return;
        }

        $this->formView->render(
            $branch,
            $vehicle,
            $this->ownerChoices($branch->requireId()),
            $this->findCustomer($vehicle->customerId())
        );
    }

    /**
     * The branch this screen is about.
     */
    private function currentBranch(): ?Branch
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['branch']) ? (int) $_GET['branch'] : 0;

        if ($raw > 0) {
            try {
                return $this->branches->get(BranchId::fromInt($raw));
            } catch (BranchNotFoundException | InvalidValueException) {
                // A stale bookmark or an edited URL. Fall through to the default
                // rather than showing an error for a navigation mistake.
                $raw = 0;
            }
        }

        return $this->branches->defaultBranch();
    }

    /**
     * Every branch, for the switcher above the list.
     *
     * @return list<Branch>
     */
    private function branchOptions(): array
    {
        return $this->branches->list(Pagination::of(100))->items;
    }

    /**
     * The branch's customers, for the owner picker on the create form.
     *
     * @return list<Customer>
     */
    private function ownerChoices(BranchId $branchId): array
    {
        return $this->customers->list($branchId, Pagination::of(self::OWNER_CHOICES))->items;
    }

    /**
     * Owner id => display name, so the list can name owners it only holds ids for.
     *
     * One read for the whole page rather than one per row: the list is already
     * capped at a page of vehicles, and their owners are drawn from the same
     * branch roster the picker uses.
     *
     * @return array<int, string>
     */
    private function ownerNames(BranchId $branchId): array
    {
        $names = [];

        foreach ($this->ownerChoices($branchId) as $customer) {
            $names[$customer->requireId()->toInt()] = $customer->name()->displayName();
        }

        return $names;
    }

    private function findCustomer(CustomerId $id): ?Customer
    {
        try {
            return $this->customers->get($id);
        } catch (CustomerNotFoundException) {
            return null;
        }
    }

    private function searchTerm(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['s']) || !is_string($_GET['s'])) {
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return trim(sanitize_text_field(wp_unslash($_GET['s'])));
    }

    private function requestedCustomerId(): ?CustomerId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['customer']) ? (int) $_GET['customer'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return CustomerId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
    }

    private function requestedVehicleId(): ?VehicleId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['vehicle']) ? (int) $_GET['vehicle'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return VehicleId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
    }

    private function renderNotices(): void
    {
        foreach ($this->notices->pull() as $notice) {
            printf(
                '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
                esc_attr(FlashNotices::ERROR === $notice['type'] ? 'error' : 'success'),
                esc_html($notice['message'])
            );
        }
    }
}
