<?php

declare(strict_types=1);

namespace AutoWashManager\Rest;

use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Booking\Command\CancelBooking;
use AutoWashManager\Application\Booking\Command\CompleteBooking;
use AutoWashManager\Application\Booking\Command\MarkBookingNoShow;
use AutoWashManager\Application\Booking\Command\RegisterBooking;
use AutoWashManager\Application\Booking\Command\StartBooking;
use AutoWashManager\Application\Customer\Command\CreateCustomer;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Dashboard\DashboardService;
use AutoWashManager\Application\Coupon\Command\CreateCoupon;
use AutoWashManager\Application\Coupon\Command\RedeemCoupon;
use AutoWashManager\Application\Coupon\CouponService;
use AutoWashManager\Application\Inventory\Command\AdjustInventoryStock;
use AutoWashManager\Application\Inventory\Command\CreateInventoryItem;
use AutoWashManager\Application\Inventory\InventoryService;
use AutoWashManager\Application\Loyalty\Command\EarnPoints;
use AutoWashManager\Application\Loyalty\Command\OpenLoyaltyAccount;
use AutoWashManager\Application\Loyalty\Command\RedeemPoints;
use AutoWashManager\Application\Loyalty\LoyaltyService;
use AutoWashManager\Application\Payment\Command\RecordPayment;
use AutoWashManager\Application\Payment\PaymentService;
use AutoWashManager\Application\Reports\ReportService;
use AutoWashManager\Application\Review\Command\SubmitReview;
use AutoWashManager\Application\Review\ReviewService;
use AutoWashManager\Application\ServiceCatalog\BookingLineAssembler;
use AutoWashManager\Application\ServiceCatalog\Command\CreateService;
use AutoWashManager\Application\ServiceCatalog\RequestedService;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Staff\Command\CreateStaff;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Application\Vehicle\Command\RegisterVehicle;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Coupon\CouponId;
use AutoWashManager\Domain\Coupon\Discount;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Name\PersonName;
use AutoWashManager\Domain\Inventory\InventoryItemId;
use AutoWashManager\Domain\Loyalty\LoyaltyAccountId;
use AutoWashManager\Domain\Payment\PaymentMethod;
use AutoWashManager\Domain\Review\Rating;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\EmailAddress;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Shared\PhoneNumber;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use AutoWashManager\Domain\Vehicle\VehicleId;
use AutoWashManager\Domain\Vehicle\VehicleType;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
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
        private readonly PaymentService $payments,
        private readonly InventoryService $inventory,
        private readonly LoyaltyService $loyalty,
        private readonly CouponService $coupons,
        private readonly StaffService $staff,
        private readonly ReviewService $reviews,
        private readonly BookingLineAssembler $lineAssembler,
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
        $this->route('/payments/summary', 'paymentsSummary', Capabilities::VIEW_REPORTS);
        $this->route('/payments/invoices', 'paymentsInvoices', Capabilities::VIEW_REPORTS);
        $this->route('/employees', 'listEmployees', Capabilities::MANAGE_BRANCHES);
        $this->route('/inventory', 'listInventory', Capabilities::MANAGE_BRANCHES);
        $this->route('/loyalty/members', 'listLoyaltyMembers', Capabilities::MANAGE_CUSTOMERS);
        $this->route('/coupons', 'listCoupons', Capabilities::MANAGE_CATALOG);
        $this->route('/reviews', 'listReviews', Capabilities::VIEW_REPORTS);

        // Writes.
        $this->route('/customers', 'createCustomer', Capabilities::MANAGE_CUSTOMERS, 'POST');
        $this->route('/vehicles', 'registerVehicle', Capabilities::MANAGE_VEHICLES, 'POST');
        $this->route('/bookings', 'createBooking', Capabilities::MANAGE_BOOKINGS, 'POST');
        $this->route('/bookings/(?P<id>\d+)/transition', 'transitionBooking', Capabilities::MANAGE_BOOKINGS, 'POST');
        $this->route('/services', 'createService', Capabilities::MANAGE_CATALOG, 'POST');
        $this->route('/employees', 'createEmployee', Capabilities::MANAGE_BRANCHES, 'POST');
        $this->route('/payments', 'recordPayment', Capabilities::MANAGE_BOOKINGS, 'POST');
        $this->route('/inventory', 'createInventoryItem', Capabilities::MANAGE_BRANCHES, 'POST');
        $this->route('/inventory/(?P<id>\d+)/adjust', 'adjustInventoryStock', Capabilities::MANAGE_BRANCHES, 'POST');
        $this->route('/loyalty/accounts', 'openLoyaltyAccount', Capabilities::MANAGE_CUSTOMERS, 'POST');
        $this->route('/loyalty/accounts/(?P<id>\d+)/earn', 'earnLoyaltyPoints', Capabilities::MANAGE_CUSTOMERS, 'POST');
        $this->route(
            '/loyalty/accounts/(?P<id>\d+)/redeem',
            'redeemLoyaltyPoints',
            Capabilities::MANAGE_CUSTOMERS,
            'POST'
        );
        $this->route('/coupons', 'createCoupon', Capabilities::MANAGE_CATALOG, 'POST');
        $this->route('/coupons/(?P<id>\d+)/redeem', 'redeemCoupon', Capabilities::MANAGE_BOOKINGS, 'POST');
        $this->route('/reviews', 'submitReview', Capabilities::MANAGE_CUSTOMERS, 'POST');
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
            'newCustomers'    => $this->customers->newCustomerCount(
                $branch->requireId(),
                $this->todayRange($branch)
            ),
            'averageRating'   => $this->reviews->averageRating($branch),
            'averageTicket'   => $this->serializer->money($revenue->averageValue),
            'returningRate'   => $this->reports->returningCustomerRate($branch),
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
            $customerId = $booking->customerId()->toInt();
            $vehicleId  = $booking->vehicleId()->toInt();

            $out[] = $this->serializer->booking(
                $booking,
                $customerNames[$customerId] ?? $this->fallbackCustomer($customerId),
                $vehicleLabels[$vehicleId] ?? $this->fallbackVehicle($vehicleId),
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

        $ids = [];
        foreach ($result->items as $customer) {
            $ids[] = $customer->requireId()->toInt();
        }

        $stats = $this->reports->customerLifetimeStats($branch, $ids);
        $tz    = $branch->timezone()->toDateTimeZone();

        $out = [];
        foreach ($result->items as $customer) {
            $out[] = $this->serializer->customer(
                $customer,
                $stats[$customer->requireId()->toInt()] ?? null,
                $tz
            );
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

    public function paymentsSummary(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $summary = $this->payments->summary($branch, $this->todayRange($branch));

        return $this->ok($this->serializer->paymentsSummary($summary));
    }

    public function paymentsInvoices(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->payments->invoices($branch, Pagination::firstPage(self::PAGE_SIZE));

        $out = [];
        foreach ($result->items as $payment) {
            $out[] = $this->serializer->invoice($payment);
        }

        return $this->ok($out);
    }

    public function listInventory(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->inventory->list($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));

        $out = [];
        foreach ($result->items as $item) {
            $out[] = $this->serializer->inventoryItem($item);
        }

        return $this->ok($out);
    }

    public function listEmployees(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->staff->list($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));

        $out = [];
        foreach ($result->items as $member) {
            $out[] = $this->serializer->staff($member);
        }

        return $this->ok($out);
    }

    public function listLoyaltyMembers(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->loyalty->members($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));

        $ids = [];
        foreach ($result->items as $account) {
            $ids[] = $account->customerId()->toInt();
        }
        $stats = $this->reports->customerLifetimeStats($branch, $ids);

        $out = [];
        foreach ($result->items as $account) {
            $customerId = $account->customerId()->toInt();
            $out[]      = $this->serializer->loyaltyMember(
                $account,
                $this->customerName($customerId),
                $stats[$customerId]->visits ?? 0
            );
        }

        return $this->ok($out);
    }

    public function listCoupons(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result   = $this->coupons->list($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));
        $currency = $branch->currency();
        $tz       = $branch->timezone()->toDateTimeZone();

        $ids = [];
        foreach ($result->items as $coupon) {
            $ids[] = $coupon->requireId()->toInt();
        }
        $revenue = $this->payments->revenueByCoupon($branch, $ids);

        $out = [];
        foreach ($result->items as $coupon) {
            $couponId = $coupon->requireId()->toInt();
            $out[]    = $this->serializer->coupon(
                $coupon,
                $currency,
                $tz,
                $revenue[$couponId] ?? Money::zero($currency)
            );
        }

        return $this->ok($out);
    }

    public function listReviews(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $result = $this->reviews->list($branch->requireId(), Pagination::firstPage(self::PAGE_SIZE));
        $tz     = $branch->timezone()->toDateTimeZone();

        $out = [];
        foreach ($result->items as $review) {
            $out[] = $this->serializer->review($review, $this->customerName($review->customerId()->toInt()), $tz);
        }

        return $this->ok($out);
    }

    // -----------------------------------------------------------------------
    // Write endpoints
    // -----------------------------------------------------------------------

    public function createCoupon(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $code = trim((string) $request->get_param('code'));
        if ('' === $code) {
            return $this->badRequest(__('A coupon code is required.', 'autowash-manager'));
        }

        try {
            $id = $this->coupons->create(new CreateCoupon(
                branchId: $branch->requireId(),
                code: $code,
                discount: $this->discountFrom($request, $branch),
                startsAt: $this->dateParam($request, 'startsAt', $branch),
                // A date-only end means "valid through the end of that day", so the
                // exclusive upper bound Coupon::isValidAt() uses is the following
                // midnight — without the shift the coupon would expire a day early.
                endsAt: $this->dateParam($request, 'endsAt', $branch)?->modify('+1 day'),
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    public function redeemCoupon(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $couponId = CouponId::fromInt((int) $request['id']);

        try {
            $coupon = $this->coupons->get($couponId);
        } catch (Throwable) {
            return $this->notFound();
        }
        if (!$coupon->branchId()->equals($branch->requireId())) {
            return $this->notFound();
        }

        try {
            $this->coupons->redeem(new RedeemCoupon($couponId));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return $this->ok(['ok' => true]);
    }

    public function openLoyaltyAccount(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $customerId = (int) $request->get_param('customerId');
        if ($customerId <= 0) {
            return $this->badRequest(__('A customer is required.', 'autowash-manager'));
        }

        try {
            $id = $this->loyalty->open(new OpenLoyaltyAccount(
                branchId: $branch->requireId(),
                customerId: CustomerId::fromInt($customerId),
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    public function earnLoyaltyPoints(WP_REST_Request $request): WP_REST_Response
    {
        return $this->applyLoyaltyPoints($request, true);
    }

    public function redeemLoyaltyPoints(WP_REST_Request $request): WP_REST_Response
    {
        return $this->applyLoyaltyPoints($request, false);
    }

    private function applyLoyaltyPoints(WP_REST_Request $request, bool $earn): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $points = $this->intOrNull($request, 'points');
        if (null === $points) {
            return $this->badRequest(__('A points amount is required.', 'autowash-manager'));
        }

        $accountId = LoyaltyAccountId::fromInt((int) $request['id']);

        try {
            $account = $this->loyalty->get($accountId);
        } catch (Throwable) {
            return $this->notFound();
        }
        if (!$account->branchId()->equals($branch->requireId())) {
            return $this->notFound();
        }

        try {
            if ($earn) {
                $this->loyalty->earn(new EarnPoints($accountId, $points));
            } else {
                $this->loyalty->redeem(new RedeemPoints($accountId, $points));
            }
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return $this->ok(['ok' => true]);
    }

    public function createInventoryItem(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $name = trim((string) $request->get_param('name'));
        $unit = trim((string) $request->get_param('unit'));

        if ('' === $name || '' === $unit) {
            return $this->badRequest(__('Name and unit are required.', 'autowash-manager'));
        }

        try {
            $id = $this->inventory->create(new CreateInventoryItem(
                branchId: $branch->requireId(),
                name: $name,
                unit: $unit,
                stock: $this->intOrNull($request, 'stock') ?? 0,
                minimum: $this->intOrNull($request, 'minimum') ?? 0,
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    public function adjustInventoryStock(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $delta = $this->intOrNull($request, 'delta');

        if (null === $delta) {
            return $this->badRequest(__('A stock delta is required.', 'autowash-manager'));
        }

        $itemId = InventoryItemId::fromInt((int) $request['id']);

        try {
            $item = $this->inventory->get($itemId);
        } catch (Throwable) {
            return $this->notFound();
        }
        if (!$item->branchId()->equals($branch->requireId())) {
            return $this->notFound();
        }

        try {
            $this->inventory->adjustStock(new AdjustInventoryStock(
                itemId: $itemId,
                delta: $delta,
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return $this->ok(['ok' => true]);
    }

    public function recordPayment(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $amount = $request->get_param('amount');
        if (null === $amount || '' === (string) $amount) {
            return $this->badRequest(__('Amount is required.', 'autowash-manager'));
        }

        try {
            $id = $this->payments->record(new RecordPayment(
                branchId: $branch->requireId(),
                amount: Money::fromDecimalString((string) $amount, $branch->currency()),
                method: PaymentMethod::tryFrom((string) $request->get_param('method')) ?? PaymentMethod::Cash,
                bookingId: BookingId::fromNullable($this->intOrNull($request, 'bookingId')),
                couponId: CouponId::fromNullable($this->intOrNull($request, 'couponId')),
                reference: $this->stringOrNull($request, 'reference'),
                notes: $this->stringOrNull($request, 'notes'),
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    public function createCustomer(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $name  = trim((string) $request->get_param('name'));
        $phone = trim((string) $request->get_param('phone'));

        if ('' === $name || '' === $phone) {
            return $this->badRequest(__('Name and phone are required.', 'autowash-manager'));
        }

        try {
            $id = $this->customers->create(new CreateCustomer(
                branchId: $branch->requireId(),
                name: PersonName::of($name),
                phone: PhoneNumber::fromInput($phone),
                email: EmailAddress::fromNullable($this->stringOrNull($request, 'email')),
                notes: $this->stringOrNull($request, 'notes'),
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    public function registerVehicle(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $customerId = (int) $request->get_param('customerId');
        $plate      = trim((string) $request->get_param('plate'));

        if ($customerId <= 0 || '' === $plate) {
            return $this->badRequest(__('Customer and plate are required.', 'autowash-manager'));
        }

        try {
            $id = $this->vehicles->register(new RegisterVehicle(
                customerId: CustomerId::fromInt($customerId),
                plate: PlateNumber::fromString($plate),
                type: VehicleType::tryFrom((string) $request->get_param('type')) ?? VehicleType::Car,
                vin: $this->stringOrNull($request, 'vin'),
                make: $this->stringOrNull($request, 'brand'),
                model: $this->stringOrNull($request, 'model'),
                modelYear: $this->intOrNull($request, 'year'),
                color: $this->stringOrNull($request, 'color'),
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    /**
     * Books a wash: resolves the chosen service into a priced line snapshot, then
     * registers the booking for the customer's vehicle at the given local time.
     */
    public function createBooking(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $customerId = (int) $request->get_param('customerId');
        $vehicleId  = (int) $request->get_param('vehicleId');
        $serviceId  = (int) $request->get_param('serviceId');

        if ($customerId <= 0 || $vehicleId <= 0 || $serviceId <= 0) {
            return $this->badRequest(__('Customer, vehicle and service are required.', 'autowash-manager'));
        }

        $start = $this->dateTimeParam($request, 'date', 'time', $branch);
        if (null === $start) {
            return $this->badRequest(__('A valid date and time are required.', 'autowash-manager'));
        }

        try {
            $lines = $this->lineAssembler->assemble(
                $branch->requireId(),
                [new RequestedService(ServiceId::fromInt($serviceId))]
            );

            $id = $this->bookings->register(new RegisterBooking(
                customerId: CustomerId::fromInt($customerId),
                vehicleId: VehicleId::fromInt($vehicleId),
                start: $start,
                lines: $lines,
                notes: $this->stringOrNull($request, 'notes'),
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    public function createService(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $name = trim((string) $request->get_param('name'));
        if ('' === $name) {
            return $this->badRequest(__('A service name is required.', 'autowash-manager'));
        }

        try {
            $id = $this->services->create(new CreateService(
                branchId: $branch->requireId(),
                name: $name,
                price: Money::fromDecimalString(
                    (string) ($request->get_param('price') ?? '0'),
                    $branch->currency()
                ),
                durationMinutes: $this->intOrNull($request, 'durationMinutes') ?? 0,
                description: $this->stringOrNull($request, 'description'),
                isPublic: (bool) $request->get_param('onlineBookable'),
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    /**
     * Adds a person to the branch roster (the Staff aggregate).
     *
     * Name, optional phone, role and commission are persisted. The employee
     * screen's performance figures (cars, revenue, average time, rating) are still
     * derived elsewhere and are not stored on Staff — they need booking→staff
     * assignment, which does not exist yet.
     */
    public function createEmployee(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $name = trim((string) $request->get_param('name'));
        if ('' === $name) {
            return $this->badRequest(__('An employee name is required.', 'autowash-manager'));
        }

        try {
            $phoneRaw = $this->stringOrNull($request, 'phone');

            $id = $this->staff->create(new CreateStaff(
                branchId: $branch->requireId(),
                fullName: $name,
                phone: null !== $phoneRaw ? PhoneNumber::fromInput($phoneRaw) : null,
                role: $this->stringOrNull($request, 'role'),
                commissionPct: $this->intOrNull($request, 'commissionPct') ?? 0,
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    public function submitReview(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $customerId = (int) $request->get_param('customerId');
        $ratingRaw  = $this->intOrNull($request, 'rating');

        if ($customerId <= 0 || null === $ratingRaw) {
            return $this->badRequest(__('A customer and a rating are required.', 'autowash-manager'));
        }

        try {
            $id = $this->reviews->submit(new SubmitReview(
                branchId: $branch->requireId(),
                customerId: CustomerId::fromInt($customerId),
                rating: Rating::of($ratingRaw),
                bookingId: BookingId::fromNullable($this->intOrNull($request, 'bookingId')),
                comment: $this->stringOrNull($request, 'comment'),
            ));
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return new WP_REST_Response(['id' => $id->toInt()], 201);
    }

    /**
     * Drive a booking through its state machine: start | complete | cancel | no_show.
     */
    public function transitionBooking(WP_REST_Request $request): WP_REST_Response
    {
        $branch = $this->requireBranch($request);
        if (!$branch instanceof Branch) {
            return $this->noBranch();
        }

        $bookingId = BookingId::fromInt((int) $request['id']);
        $action    = (string) $request->get_param('action');

        try {
            $booking = $this->bookings->get($bookingId);
        } catch (Throwable) {
            return $this->notFound();
        }
        if (!$booking->branchId()->equals($branch->requireId())) {
            return $this->notFound();
        }

        try {
            match ($action) {
                'start'    => $this->bookings->start(new StartBooking($bookingId)),
                'complete' => $this->bookings->complete(new CompleteBooking($bookingId)),
                'cancel'   => $this->bookings->cancel(new CancelBooking($bookingId)),
                'no_show'  => $this->bookings->markNoShow(new MarkBookingNoShow($bookingId)),
                default    => throw new InvalidValueException(
                    sprintf('Unknown booking action "%s".', $action)
                ),
            };
        } catch (InvalidValueException $e) {
            return $this->badRequest($e->getMessage());
        } catch (Throwable $e) {
            return $this->unprocessable($e->getMessage());
        }

        return $this->ok(['ok' => true]);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function stringOrNull(WP_REST_Request $request, string $key): ?string
    {
        $value = $request->get_param($key);
        if (null === $value) {
            return null;
        }
        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }

    private function intOrNull(WP_REST_Request $request, string $key): ?int
    {
        $value = $request->get_param($key);

        return null === $value || '' === $value ? null : (int) $value;
    }

    private function requireBranch(WP_REST_Request $request): ?Branch
    {
        $requested = (int) ($request->get_param('branch') ?? 0);

        return $this->branchContext->resolve($requested);
    }

    /**
     * Builds a Discount from the request: a percentage (1..100) or a fixed amount
     * given as a major-unit decimal, converted to the branch currency's minor
     * units.
     *
     * @throws InvalidValueException
     */
    private function discountFrom(WP_REST_Request $request, Branch $branch): Discount
    {
        $value = (string) ($request->get_param('discountValue') ?? '0');

        if ('percentage' === (string) $request->get_param('discountType')) {
            return Discount::percentage((int) $value);
        }

        return Discount::fixed(Money::fromDecimalString($value, $branch->currency())->minorUnits);
    }

    /**
     * A `Y-m-d` request value parsed at the start of that day in the branch's
     * timezone, or null when absent or malformed.
     */
    private function dateParam(WP_REST_Request $request, string $key, Branch $branch): ?DateTimeImmutable
    {
        $raw = $this->stringOrNull($request, $key);
        if (null === $raw) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $raw,
            $branch->timezone()->toDateTimeZone()
        );

        return false === $parsed ? null : $parsed;
    }

    /**
     * Combines a `Y-m-d` date param and an `H:i` time param into a single instant
     * in the branch's timezone, or null when either is absent or malformed.
     */
    private function dateTimeParam(
        WP_REST_Request $request,
        string $dateKey,
        string $timeKey,
        Branch $branch
    ): ?DateTimeImmutable {
        $date = $this->stringOrNull($request, $dateKey);
        $time = $this->stringOrNull($request, $timeKey);

        if (null === $date || null === $time) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i',
            $date . ' ' . $time,
            $branch->timezone()->toDateTimeZone()
        );

        return false === $parsed ? null : $parsed;
    }

    /**
     * The branch-local day containing now, as a UTC range — midnight to the next
     * midnight in the branch's timezone, converted to UTC to match stored values.
     */
    private function todayRange(Branch $branch): DateRange
    {
        $tz    = $branch->timezone()->toDateTimeZone();
        $utc   = new DateTimeZone('UTC');
        $start = (new DateTimeImmutable('now', $tz))->setTime(0, 0);
        $end   = $start->modify('+1 day');

        return DateRange::between($start->setTimezone($utc), $end->setTimezone($utc));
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

    private function customerName(int $id): string
    {
        try {
            return $this->customers->get(CustomerId::fromInt($id))->name()->displayName();
        } catch (\Throwable) {
            return $this->fallbackCustomer($id);
        }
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

    /**
     * The record does not exist, or belongs to another branch — reported the same
     * way in both cases so a caller cannot probe another branch's ids for
     * existence. Writes addressed by surrogate id are branch-checked before they
     * mutate; a mismatch lands here.
     */
    private function notFound(): WP_REST_Response
    {
        return new WP_REST_Response(
            ['code' => 'not_found', 'message' => __('Not found at this branch.', 'autowash-manager')],
            404
        );
    }

    private function badRequest(string $message): WP_REST_Response
    {
        return new WP_REST_Response(['code' => 'invalid_input', 'message' => $message], 400);
    }

    private function unprocessable(string $message): WP_REST_Response
    {
        return new WP_REST_Response(['code' => 'rule_violation', 'message' => $message], 422);
    }

    /**
     * @param non-falsy-string $path
     */
    private function route(string $path, string $method, string $capability, string $httpMethod = 'GET'): void
    {
        register_rest_route(
            self::NAMESPACE,
            $path,
            [
                'methods'             => $httpMethod,
                'callback'            => [$this, $method],
                'permission_callback' => static fn (): bool => current_user_can($capability),
            ]
        );
    }
}
