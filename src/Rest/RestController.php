<?php

declare(strict_types=1);

namespace AutoWashManager\Rest;

use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Dashboard\DashboardService;
use AutoWashManager\Application\Reports\ReportService;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Vehicle\VehicleId;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The REST surface consumed by the SparkleWash web app (webapp/).
 *
 * Read-only for now: every route delegates to the same application services the
 * wp-admin screens use, is branch-scoped through BranchContext, and is gated on
 * the same capability as its matching admin screen. Writes (POST/PUT/DELETE)
 * will be layered on next, reusing the command side of those services.
 *
 * Namespace: `autowash/v1` — see docs/webapp-integration.md.
 */
final class RestController implements SubscriberInterface
{
    private const NAMESPACE = 'autowash/v1';
    private const PAGE_SIZE = 100;

    public function __construct(
        private readonly BranchContext $branchContext,
        private readonly Serializer $serializer,
        private readonly DashboardService $dashboard,
        private readonly ReportService $reports,
        private readonly BookingService $bookings,
        private readonly CustomerService $customers,
        private readonly VehicleService $vehicles,
        private readonly ServiceCatalogService $services,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'rest_api_init' => 'registerRoutes',
        ];
    }

    public function registerRoutes(): void
    {
        $this->route('/dashboard/summary', 'dashboardSummary', Capabilities::MANAGE_BOOKINGS);
        $this->route('/bookings', 'listBookings', Capabilities::MANAGE_BOOKINGS);
        $this->route('/customers', 'listCustomers', Capabilities::MANAGE_CUSTOMERS);
        $this->route('/customers/(?P<id>\d+)/history', 'customerHistory', Capabilities::MANAGE_CUSTOMERS);
        $this->route('/vehicles', 'listVehicles', Capabilities::MANAGE_VEHICLES);
        $this->route('/services', 'listServices', Capabilities::MANAGE_CATALOG);
    }

    // -----------------------------------------------------------------------
    // Endpoints
    // -----------------------------------------------------------------------

    public function dashboardSummary(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $summary = $this->dashboard->summarise($branch);
        $revenue = $this->reports->revenueToday($branch);

        return $this->ok([
            'todayRevenue'    => $this->serializer->money($revenue->completedRevenue),
            'carsToday'       => $summary->completedTodayCount,
            'bookingsToday'   => $summary->todayTotal,
            'pendingBookings' => $summary->scheduledCount,
            'newCustomers'    => 0,
            'averageRating'   => 0,
            'averageTicket'   => $this->serializer->money($revenue->averageValue),
            'returningRate'   => 0,
        ]);
    }

    public function listBookings(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->bookings->list($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));

        /** @var list<Booking> $items */
        $items = $result->items;

        $customerNames = $this->customerNames($items);
        $vehicleLabels = $this->vehicleLabels($items);
        $tz            = $branch->timezone()->toDateTimeZone();

        $out = [];
        foreach ($items as $booking) {
            $out[] = $this->serializer->booking(
                $booking,
                $customerNames[$booking->customerId()->toInt()] ?? $this->fallbackCustomer($booking->customerId()->toInt()),
                $vehicleLabels[$booking->vehicleId()->toInt()] ?? $this->fallbackVehicle($booking->vehicleId()->toInt()),
                $tz
            );
        }

        return $this->ok($out);
    }

    public function listCustomers(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->customers->list($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));

        $out = [];
        foreach ($result->items as $customer) {
            $out[] = $this->serializer->customer($customer);
        }

        return $this->ok($out);
    }

    public function customerHistory(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $customerId = CustomerId::fromInt((int) $request['id']);
        $result     = $this->bookings->listForCustomer(
            $branch->requireId(),
            $customerId,
            Pagination::firstPage(self::PAGE_SIZE)
        );
        $tz = $branch->timezone()->toDateTimeZone();

        $out = [];
        foreach ($result->items as $booking) {
            $start = $booking->window()->start->setTimezone($tz);
            $out[] = [
                'date'    => $start->format('d M'),
                'service' => $this->historyLabel($booking),
                'amount'  => $this->serializer->money($booking->total()),
            ];
        }

        return $this->ok($out);
    }

    public function listVehicles(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->vehicles->list($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));

        $out = [];
        foreach ($result->items as $vehicle) {
            $out[] = $this->serializer->vehicle($vehicle);
        }

        return $this->ok($out);
    }

    public function listServices(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->services->list($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));

        $out = [];
        foreach ($result->items as $service) {
            $out[] = $this->serializer->service($service);
        }

        return $this->ok($out);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function requireBranch(WP_REST_Request $request): ?Branch
    {
        $requested = (int) ($request->get_param('branch') ?? 0);

        return $this->branchContext->resolve($requested);
    }

    /**
     * @param list<Booking> $bookings
     *
     * @return array<int, string> Customer id => display name.
     */
    private function customerNames(array $bookings): array
    {
        $names = [];
        foreach ($this->uniqueIds($bookings, static fn (Booking $b): int => $b->customerId()->toInt()) as $id) {
            try {
                $names[$id] = $this->customers->get(CustomerId::fromInt($id))->name()->displayName();
            } catch (\Throwable) {
                $names[$id] = $this->fallbackCustomer($id);
            }
        }

        return $names;
    }

    /**
     * @param list<Booking> $bookings
     *
     * @return array<int, string> Vehicle id => label.
     */
    private function vehicleLabels(array $bookings): array
    {
        $labels = [];
        foreach ($this->uniqueIds($bookings, static fn (Booking $b): int => $b->vehicleId()->toInt()) as $id) {
            try {
                $labels[$id] = $this->serializer->vehicle($this->vehicles->get(VehicleId::fromInt($id)))['label'];
            } catch (\Throwable) {
                $labels[$id] = $this->fallbackVehicle($id);
            }
        }

        return $labels;
    }

    /**
     * @param list<Booking>          $bookings
     * @param callable(Booking):int  $extract
     *
     * @return list<int>
     */
    private function uniqueIds(array $bookings, callable $extract): array
    {
        $ids = [];
        foreach ($bookings as $booking) {
            $ids[$extract($booking)] = true;
        }

        return array_map('intval', array_keys($ids));
    }

    private function historyLabel(Booking $booking): string
    {
        $lines = $booking->lines();

        return [] === $lines ? $booking->reference()->value : $lines[0]->name();
    }

    private function fallbackCustomer(int $id): string
    {
        /* translators: %d: customer identifier. */
        return sprintf(__('Customer #%d', 'autowash-manager'), $id);
    }

    private function fallbackVehicle(int $id): string
    {
        /* translators: %d: vehicle identifier. */
        return sprintf(__('Vehicle #%d', 'autowash-manager'), $id);
    }

    /**
     * @param array<string,mixed>|list<mixed> $data
     */
    private function ok(array $data): WP_REST_Response
    {
        return new WP_REST_Response($data, 200);
    }

    private function noBranch(): WP_REST_Response
    {
        return new WP_REST_Response(
            ['code' => 'no_branch', 'message' => __('No branch configured.', 'autowash-manager')],
            409
        );
    }

    private function route(string $path, string $method, string $capability): void
    {
        register_rest_route(
            self::NAMESPACE,
            $path,
            [
                'methods'             => 'GET',
                'callback'            => [$this, $method],
                'permission_callback' => static fn (): bool => current_user_can($capability),
            ]
        );
    }
}
