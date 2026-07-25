<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Booking;

use AutoWashManager\Admin\Booking\View\BookingFormView;
use AutoWashManager\Admin\Booking\View\BookingListView;
use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Booking\Exception\BookingNotFoundException;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleId;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Renders the booking screens.
 *
 * Reads only, exactly as every other screen does: every write arrives at
 * admin-post.php. It still checks the capability, because a menu callback is
 * reachable by URL even when the entry is hidden.
 *
 * FOUR APPLICATION SERVICES, THE WIDEST IN THE PROJECT, and each is here because
 * a booking is a composition of four other things. BookingService answers
 * everything about bookings; BranchService supplies the branch and its TIMEZONE;
 * CustomerService and VehicleService resolve the ids a booking holds into names
 * and plates; ServiceCatalogService supplies the catalogue the line picker offers.
 * A booking references all of them by id and can never load them, so somebody has
 * to resolve those ids, and doing it through approved read APIs is what keeps a
 * repository out of Presentation.
 *
 * FIVE FILTERS, ALL OPTIONAL, ALL SURVIVING PAGINATION. Reference lookup is exact
 * and short-circuits everything else — a quoted reference is an unambiguous
 * request. Otherwise: an owner filter, a vehicle filter, or a date range with an
 * optional status. With none of them, the whole branch.
 *
 * DATES ARE READ AND SHOWN IN THE BRANCH'S TIMEZONE. The filter range is
 * converted to UTC before it reaches scheduledBetween(), because the Application
 * layer is UTC-only. Without that, a branch in Asia/Riyadh asking for "today"
 * would get a window three hours out.
 */
final class BookingScreen
{
    public const SLUG = 'autowash-bookings';

    private const PER_PAGE = 20;

    /**
     * How many customers, vehicles and services the pickers offer. Past this a
     * select is the wrong control; arriving from a customer's own row is the
     * designed route and carries the owner in the URL.
     */
    private const CHOICES = 200;

    public function __construct(
        private readonly BookingService $bookings,
        private readonly BranchService $branches,
        private readonly CustomerService $customers,
        private readonly VehicleService $vehicles,
        private readonly ServiceCatalogService $services,
        private readonly BookingListView $listView,
        private readonly BookingFormView $formView,
        private readonly FlashNotices $notices,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_BOOKINGS)) {
            wp_die(
                esc_html__('You do not have permission to manage bookings.', 'autowash-manager'),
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
        $branchId = $branch->requireId();

        // A quoted reference is an unambiguous request; it wins over every filter.
        $reference = $this->requestedReference();

        if (null !== $reference) {
            $found = $this->bookings->findByReference($branchId, $reference);

            if (null === $found) {
                $this->listView->renderReferenceMiss($branch, $reference->value);

                return;
            }

            $this->renderDetail($branch, $found->requireId());

            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $pagination = Pagination::of(self::PER_PAGE, $page);
        $ownerId    = $this->requestedCustomerId();
        $vehicleId  = $this->requestedVehicleId();
        $status     = $this->requestedStatus();
        $from       = $this->requestedDate('from');
        $to         = $this->requestedDate('to');

        $bookings = $this->resolveList(
            $branch,
            $pagination,
            $ownerId,
            $vehicleId,
            $status,
            $from,
            $to
        );

        $this->listView->render(
            $branch,
            $bookings,
            $this->branchOptions(),
            $this->customerNames($branchId),
            $this->vehiclePlates($branchId),
            [
                'status'   => null === $status ? '' : $status->value,
                'from'     => $from ?? '',
                'to'       => $to ?? '',
                'customer' => null === $ownerId ? 0 : $ownerId->toInt(),
                'vehicle'  => null === $vehicleId ? 0 : $vehicleId->toInt(),
            ]
        );
    }

    /**
     * Chooses which read the active filters call for.
     *
     * The order is deliberate: the narrowest scope wins. An owner or a vehicle
     * filter is a specific question about one party's history; a date range is the
     * day view; with neither, the whole branch.
     *
     * @return PaginatedResult<\AutoWashManager\Domain\Booking\Booking>
     */
    private function resolveList(
        Branch $branch,
        Pagination $pagination,
        ?CustomerId $ownerId,
        ?VehicleId $vehicleId,
        ?BookingStatus $status,
        ?string $from,
        ?string $to
    ): PaginatedResult {
        $branchId = $branch->requireId();

        if (null !== $ownerId) {
            return $this->bookings->listForCustomer($branchId, $ownerId, $pagination);
        }

        if (null !== $vehicleId) {
            return $this->bookings->listForVehicle($branchId, $vehicleId, $pagination);
        }

        if (null !== $from || null !== $to || null !== $status) {
            return $this->bookings->scheduledBetween(
                $branchId,
                null === $status ? [] : [$status],
                $this->utcRange($branch, $from, $to),
                $pagination
            );
        }

        return $this->bookings->list($branchId, $pagination);
    }

    /**
     * Turns the operator's local date bounds into a UTC range.
     *
     * The bounds are inclusive whole days in the BRANCH'S timezone — an operator
     * asking for "1 August" means their first-to-last minute of that day, not
     * UTC's. A missing bound widens rather than narrows: an open-ended range is a
     * more useful default than an empty result.
     */
    private function utcRange(Branch $branch, ?string $from, ?string $to): DateRange
    {
        $local = $branch->timezone()->toDateTimeZone();
        $utc   = new DateTimeZone('UTC');

        $start = new DateTimeImmutable(($from ?? '1970-01-01') . ' 00:00:00', $local);
        $end   = new DateTimeImmutable(($to ?? '2100-12-31') . ' 23:59:59', $local);

        return DateRange::between($start->setTimezone($utc), $end->setTimezone($utc));
    }

    private function renderCreate(Branch $branch): void
    {
        $branchId = $branch->requireId();
        $ownerId  = $this->requestedCustomerId();

        $this->formView->renderCreate(
            $branch,
            $this->customerChoices($branchId),
            $this->vehicleChoices($branchId, $ownerId),
            $this->serviceChoices($branchId),
            null === $ownerId ? null : $this->findCustomer($ownerId)
        );
    }

    private function renderEdit(Branch $branch): void
    {
        $bookingId = $this->requestedBookingId();

        if (null === $bookingId) {
            $this->renderList($branch);

            return;
        }

        $this->renderDetail($branch, $bookingId);
    }

    private function renderDetail(Branch $branch, BookingId $bookingId): void
    {
        try {
            $booking = $this->bookings->get($bookingId);
        } catch (BookingNotFoundException) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('That booking no longer exists.', 'autowash-manager')
            );

            $this->listView->render(
                $branch,
                $this->bookings->list($branch->requireId(), Pagination::of(self::PER_PAGE)),
                $this->branchOptions(),
                $this->customerNames($branch->requireId()),
                $this->vehiclePlates($branch->requireId()),
                []
            );

            return;
        }

        $this->formView->renderDetail(
            $branch,
            $booking,
            $this->findCustomer($booking->customerId()),
            $this->findVehicle($booking->vehicleId()),
            $this->serviceChoices($branch->requireId())
        );
    }

    // -----------------------------------------------------------------------
    // Request reading
    // -----------------------------------------------------------------------

    private function currentBranch(): ?Branch
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['branch']) ? (int) $_GET['branch'] : 0;

        if ($raw > 0) {
            try {
                return $this->branches->get(BranchId::fromInt($raw));
            } catch (BranchNotFoundException | InvalidValueException) {
                // A stale bookmark or an edited URL. Fall through to the default.
                $raw = 0;
            }
        }

        return $this->branches->defaultBranch();
    }

    /**
     * @return list<Branch>
     */
    private function branchOptions(): array
    {
        return $this->branches->list(Pagination::of(100))->items;
    }

    /**
     * @return list<Customer>
     */
    private function customerChoices(BranchId $branchId): array
    {
        return $this->customers->list($branchId, Pagination::of(self::CHOICES))->items;
    }

    /**
     * The vehicles the picker offers — narrowed to one owner when the form was
     * reached from a customer's row, which is the designed route.
     *
     * @return list<Vehicle>
     */
    private function vehicleChoices(BranchId $branchId, ?CustomerId $ownerId): array
    {
        return null === $ownerId
            ? $this->vehicles->list($branchId, Pagination::of(self::CHOICES))->items
            : $this->vehicles->listForCustomer($branchId, $ownerId, Pagination::of(self::CHOICES))->items;
    }

    /**
     * The catalogue, for the line picker. Retired services are filtered out here
     * rather than offered and then refused by the assembler.
     *
     * @return list<\AutoWashManager\Domain\ServiceCatalog\Service>
     */
    private function serviceChoices(BranchId $branchId): array
    {
        return array_values(array_filter(
            $this->services->list($branchId, Pagination::of(self::CHOICES))->items,
            static fn (\AutoWashManager\Domain\ServiceCatalog\Service $s): bool => $s->isActive()
        ));
    }

    /**
     * Customer id => display name, so the list can name owners it holds ids for.
     *
     * @return array<int, string>
     */
    private function customerNames(BranchId $branchId): array
    {
        $names = [];

        foreach ($this->customerChoices($branchId) as $customer) {
            $names[$customer->requireId()->toInt()] = $customer->name()->displayName();
        }

        return $names;
    }

    /**
     * Vehicle id => plate.
     *
     * @return array<int, string>
     */
    private function vehiclePlates(BranchId $branchId): array
    {
        $plates = [];

        foreach ($this->vehicles->list($branchId, Pagination::of(self::CHOICES))->items as $vehicle) {
            $plates[$vehicle->requireId()->toInt()] = $vehicle->plate()->display();
        }

        return $plates;
    }

    private function findCustomer(CustomerId $id): ?Customer
    {
        try {
            return $this->customers->get($id);
        } catch (CustomerNotFoundException) {
            return null;
        }
    }

    private function findVehicle(VehicleId $id): ?Vehicle
    {
        try {
            return $this->vehicles->get($id);
        } catch (VehicleNotFoundException) {
            return null;
        }
    }

    private function requestedReference(): ?BookingReference
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['ref']) || !is_string($_GET['ref'])) {
            return null;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = trim(sanitize_text_field(wp_unslash($_GET['ref'])));

        if ('' === $raw) {
            return null;
        }

        try {
            return BookingReference::fromString($raw);
        } catch (InvalidValueException) {
            // A malformed reference cannot match anything; treat it as no filter
            // rather than an error for a typo.
            return null;
        }
    }

    private function requestedStatus(): ?BookingStatus
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['status']) ? sanitize_key(wp_unslash((string) $_GET['status'])) : '';

        return '' === $raw ? null : BookingStatus::tryFrom($raw);
    }

    /**
     * A `Y-m-d` bound, or null when absent or malformed.
     */
    private function requestedDate(string $key): ?string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
            return null;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = trim(sanitize_text_field(wp_unslash($_GET[$key])));

        return 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? $raw : null;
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

    private function requestedBookingId(): ?BookingId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['booking']) ? (int) $_GET['booking'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return BookingId::fromInt($raw);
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
