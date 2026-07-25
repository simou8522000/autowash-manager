<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\ServiceCatalog;

use AutoWashManager\Admin\ServiceCatalog\View\ServiceFormView;
use AutoWashManager\Admin\ServiceCatalog\View\ServiceListView;
use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\Exception\ServiceNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Renders the catalogue screens.
 *
 * Reads only, exactly as BranchScreen does: every write arrives at
 * admin-post.php. It still checks the capability, because a menu callback is
 * reachable by URL even when the entry is hidden.
 *
 * THE ONE STRUCTURAL DIFFERENCE FROM BRANCH: a catalogue belongs to a branch, so
 * every screen here needs a branch to be about. It comes from the `branch` query
 * argument, falling back to the default branch. Falling back to "the first row
 * returned" would silently change as branches are added, which is why
 * BranchService exposes the default explicitly.
 *
 * An installation with no branches shows an empty state pointing at the branch
 * screen rather than an error: a catalogue cannot exist before a location does,
 * and that is a setup step, not a fault.
 */
final class ServiceScreen
{
    public const SLUG = 'autowash-services';

    private const PER_PAGE = 20;

    public function __construct(
        private readonly ServiceCatalogService $services,
        private readonly BranchService $branches,
        private readonly ServiceListView $listView,
        private readonly ServiceFormView $formView,
        private readonly FlashNotices $notices,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_CATALOG)) {
            wp_die(
                esc_html__('You do not have permission to manage the service catalogue.', 'autowash-manager'),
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
            'new'   => $this->formView->render($branch, null),
            'edit'  => $this->renderEdit($branch),
            default => $this->renderList($branch),
        };
    }

    private function renderList(Branch $branch): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $this->listView->render(
            $branch,
            $this->services->list($branch->requireId(), Pagination::of(self::PER_PAGE, $page)),
            $this->branchOptions()
        );
    }

    private function renderEdit(Branch $branch): void
    {
        $serviceId = $this->requestedServiceId();

        if (null === $serviceId) {
            $this->renderList($branch);

            return;
        }

        try {
            $this->formView->render($branch, $this->services->get($serviceId));
        } catch (ServiceNotFoundException) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('That service no longer exists.', 'autowash-manager')
            );

            $this->renderList($branch);
        }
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

    private function requestedServiceId(): ?ServiceId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['service']) ? (int) $_GET['service'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return ServiceId::fromInt($raw);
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
