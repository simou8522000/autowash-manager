<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Dashboard\DashboardService;
use AutoWashManager\Application\Coupon\CouponService;
use AutoWashManager\Application\Inventory\InventoryService;
use AutoWashManager\Application\Loyalty\LoyaltyService;
use AutoWashManager\Application\Payment\PaymentService;
use AutoWashManager\Application\Reports\ReportService;
use AutoWashManager\Application\Review\ReviewService;
use AutoWashManager\Application\ServiceCatalog\BookingLineAssembler;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Rest\BranchContext;
use AutoWashManager\Rest\RestController;
use AutoWashManager\Rest\Serializer;

/**
 * Wires the REST API consumed by the SparkleWash web app (webapp/).
 *
 * Bindings are cheap to register but the controller — and the chain of
 * application services it pulls in — is resolved lazily inside the
 * `rest_api_init` closure, which only fires on REST requests. A frontend page
 * view therefore constructs none of this, matching the request-context lazy
 * loading the rest of the plugin follows (ARCHITECTURE.md §16.3). That is why
 * this provider does not gate on isEnabled(): the laziness lives at the hook.
 */
final class RestProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            BranchContext::class,
            static fn (Container $c): BranchContext => new BranchContext(
                $c->get(BranchService::class)
            )
        );

        $container->singleton(Serializer::class, static fn (): Serializer => new Serializer());

        $container->singleton(
            RestController::class,
            static fn (Container $c): RestController => new RestController(
                $c->get(BranchContext::class),
                $c->get(Serializer::class),
                $c->get(DashboardService::class),
                $c->get(ReportService::class),
                $c->get(BookingService::class),
                $c->get(CustomerService::class),
                $c->get(VehicleService::class),
                $c->get(ServiceCatalogService::class),
                $c->get(PaymentService::class),
                $c->get(InventoryService::class),
                $c->get(LoyaltyService::class),
                $c->get(CouponService::class),
                $c->get(StaffService::class),
                $c->get(ReviewService::class),
                $c->get(BookingLineAssembler::class)
            )
        );
    }

    public function boot(Container $container): void
    {
        add_action('rest_api_init', static function () use ($container): void {
            /** @var RestController $controller */
            $controller = $container->get(RestController::class);
            $controller->registerRoutes();
        });
    }
}
