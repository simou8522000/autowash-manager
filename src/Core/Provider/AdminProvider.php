<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Admin\App\AppScreen;
use AutoWashManager\Admin\Booking\BookingController;
use AutoWashManager\Admin\Booking\BookingScreen;
use AutoWashManager\Admin\Booking\View\BookingFormView;
use AutoWashManager\Admin\Booking\View\BookingListView;
use AutoWashManager\Admin\Branch\BranchController;
use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Admin\Branch\View\BranchFormView;
use AutoWashManager\Admin\Branch\View\BranchListView;
use AutoWashManager\Admin\Customer\CustomerController;
use AutoWashManager\Admin\Customer\CustomerScreen;
use AutoWashManager\Admin\Customer\View\CustomerFormView;
use AutoWashManager\Admin\Customer\View\CustomerListView;
use AutoWashManager\Admin\Dashboard\DashboardScreen;
use AutoWashManager\Admin\Dashboard\View\DashboardView;
use AutoWashManager\Admin\Menu\AdminMenu;
use AutoWashManager\Admin\Reports\ReportsScreen;
use AutoWashManager\Admin\Reports\View\ReportsView;
use AutoWashManager\Admin\Settings\SettingsController;
use AutoWashManager\Admin\Settings\SettingsScreen;
use AutoWashManager\Admin\Settings\View\SettingsView;
use AutoWashManager\Admin\ServiceCatalog\ServiceController;
use AutoWashManager\Admin\ServiceCatalog\ServiceScreen;
use AutoWashManager\Admin\ServiceCatalog\View\ServiceFormView;
use AutoWashManager\Admin\ServiceCatalog\View\ServiceListView;
use AutoWashManager\Admin\Notice\NoticeService;
use AutoWashManager\Admin\Staff\StaffController;
use AutoWashManager\Admin\Staff\StaffScreen;
use AutoWashManager\Admin\Staff\View\StaffFormView;
use AutoWashManager\Admin\Staff\View\StaffListView;
use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Admin\Vehicle\VehicleController;
use AutoWashManager\Admin\Vehicle\VehicleScreen;
use AutoWashManager\Admin\Vehicle\View\VehicleFormView;
use AutoWashManager\Admin\Vehicle\View\VehicleListView;
use AutoWashManager\Admin\WashBay\View\WashBayFormView;
use AutoWashManager\Admin\WashBay\View\WashBayListView;
use AutoWashManager\Admin\WashBay\WashBayController;
use AutoWashManager\Admin\WashBay\WashBayScreen;
use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Dashboard\DashboardService;
use AutoWashManager\Application\Reports\ReportService;
use AutoWashManager\Application\ServiceCatalog\BookingLineAssembler;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Core\Config\Config;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Plugin;
use AutoWashManager\Core\Lifecycle\SchemaUpdaterInterface;

/**
 * Wires wp-admin services.
 *
 * isEnabled() returns false outside the admin area, so none of these bindings
 * are even registered on a frontend request. This is the request-context lazy
 * loading described in ARCHITECTURE.md §16.3: a visitor reading a blog post
 * never constructs an admin object.
 *
 * REST requests are excluded despite technically satisfying is_admin(), which
 * returns true for admin-ajax.php and REST calls routed through wp-admin. Admin
 * screen services have no business loading during an API call.
 */
final class AdminProvider extends AbstractServiceProvider
{
    public function isEnabled(): bool
    {
        if (!is_admin()) {
            return false;
        }

        if (defined('REST_REQUEST') && REST_REQUEST) {
            return false;
        }

        return !wp_doing_ajax();
    }

    public function register(Container $container): void
    {
        $container->singleton(
            NoticeService::class,
            static fn (Container $c): NoticeService => new NoticeService(
                $c->get(SchemaUpdaterInterface::class)
            )
        );

        $container->singleton(
            FlashNotices::class,
            static fn (): FlashNotices => new FlashNotices()
        );

        $container->singleton(BranchListView::class, static fn (): BranchListView => new BranchListView());
        $container->singleton(BranchFormView::class, static fn (): BranchFormView => new BranchFormView());

        // The screen reads and the controller writes; both depend on the
        // Application service, and neither can reach a repository.
        $container->singleton(
            BranchScreen::class,
            static fn (Container $c): BranchScreen => new BranchScreen(
                $c->get(BranchService::class),
                $c->get(BranchListView::class),
                $c->get(BranchFormView::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(
            BranchController::class,
            static fn (Container $c): BranchController => new BranchController(
                $c->get(BranchService::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(ServiceListView::class, static fn (): ServiceListView => new ServiceListView());
        $container->singleton(ServiceFormView::class, static fn (): ServiceFormView => new ServiceFormView());

        $container->singleton(
            ServiceScreen::class,
            static fn (Container $c): ServiceScreen => new ServiceScreen(
                $c->get(ServiceCatalogService::class),
                $c->get(BranchService::class),
                $c->get(ServiceListView::class),
                $c->get(ServiceFormView::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(
            ServiceController::class,
            static fn (Container $c): ServiceController => new ServiceController(
                $c->get(ServiceCatalogService::class),
                $c->get(BranchService::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(StaffListView::class, static fn (): StaffListView => new StaffListView());
        $container->singleton(StaffFormView::class, static fn (): StaffFormView => new StaffFormView());

        $container->singleton(
            StaffScreen::class,
            static fn (Container $c): StaffScreen => new StaffScreen(
                $c->get(StaffService::class),
                $c->get(BranchService::class),
                $c->get(StaffListView::class),
                $c->get(StaffFormView::class),
                $c->get(FlashNotices::class)
            )
        );

        // One collaborator, unlike ServiceController: nothing on a staff record
        // is denominated in a currency, so the branch is never dereferenced here.
        $container->singleton(
            StaffController::class,
            static fn (Container $c): StaffController => new StaffController(
                $c->get(StaffService::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(WashBayListView::class, static fn (): WashBayListView => new WashBayListView());
        $container->singleton(WashBayFormView::class, static fn (): WashBayFormView => new WashBayFormView());

        $container->singleton(
            WashBayScreen::class,
            static fn (Container $c): WashBayScreen => new WashBayScreen(
                $c->get(WashBayService::class),
                $c->get(BranchService::class),
                $c->get(WashBayListView::class),
                $c->get(WashBayFormView::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(
            WashBayController::class,
            static fn (Container $c): WashBayController => new WashBayController(
                $c->get(WashBayService::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(CustomerListView::class, static fn (): CustomerListView => new CustomerListView());
        $container->singleton(CustomerFormView::class, static fn (): CustomerFormView => new CustomerFormView());

        $container->singleton(
            CustomerScreen::class,
            static fn (Container $c): CustomerScreen => new CustomerScreen(
                $c->get(CustomerService::class),
                $c->get(BranchService::class),
                $c->get(CustomerListView::class),
                $c->get(CustomerFormView::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(
            CustomerController::class,
            static fn (Container $c): CustomerController => new CustomerController(
                $c->get(CustomerService::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(VehicleListView::class, static fn (): VehicleListView => new VehicleListView());
        $container->singleton(VehicleFormView::class, static fn (): VehicleFormView => new VehicleFormView());

        // Three application services: vehicles, the branch this screen is about,
        // and customers — a vehicle holds only its owner's id, so somebody has to
        // resolve names, and doing it through the approved read API is what keeps
        // a repository out of Presentation.
        $container->singleton(
            VehicleScreen::class,
            static fn (Container $c): VehicleScreen => new VehicleScreen(
                $c->get(VehicleService::class),
                $c->get(BranchService::class),
                $c->get(CustomerService::class),
                $c->get(VehicleListView::class),
                $c->get(VehicleFormView::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(
            VehicleController::class,
            static fn (Container $c): VehicleController => new VehicleController(
                $c->get(VehicleService::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(BookingListView::class, static fn (): BookingListView => new BookingListView());
        $container->singleton(BookingFormView::class, static fn (): BookingFormView => new BookingFormView());

        // Four application services, the widest screen in the project, because a
        // booking is a composition of four other things and holds all of them by
        // id. Resolving those ids through approved read APIs is what keeps a
        // repository out of Presentation.
        $container->singleton(
            BookingScreen::class,
            static fn (Container $c): BookingScreen => new BookingScreen(
                $c->get(BookingService::class),
                $c->get(BranchService::class),
                $c->get(CustomerService::class),
                $c->get(VehicleService::class),
                $c->get(ServiceCatalogService::class),
                $c->get(BookingListView::class),
                $c->get(BookingFormView::class),
                $c->get(FlashNotices::class)
            )
        );

        // BranchService for the timezone the operator types in; the assembler
        // because booking lines are catalogue snapshots and only it may build them.
        $container->singleton(
            BookingController::class,
            static fn (Container $c): BookingController => new BookingController(
                $c->get(BookingService::class),
                $c->get(BranchService::class),
                $c->get(BookingLineAssembler::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(DashboardView::class, static fn (): DashboardView => new DashboardView());

        // The dashboard reads only. It resolves the branch and turns the ids in
        // the summary's booking lists into names; DashboardService does the
        // assembly. No controller, because there is nothing to write.
        $container->singleton(
            DashboardScreen::class,
            static fn (Container $c): DashboardScreen => new DashboardScreen(
                $c->get(DashboardService::class),
                $c->get(BranchService::class),
                $c->get(CustomerService::class),
                $c->get(VehicleService::class),
                $c->get(DashboardView::class)
            )
        );

        $container->singleton(ReportsView::class, static fn (): ReportsView => new ReportsView());

        // Read-only, and the money screen (gated on VIEW_REPORTS in the menu). It
        // resolves the branch and names the top-customer rows; ReportService does
        // every figure. No controller, because there is nothing to write.
        $container->singleton(
            ReportsScreen::class,
            static fn (Container $c): ReportsScreen => new ReportsScreen(
                $c->get(ReportService::class),
                $c->get(BranchService::class),
                $c->get(CustomerService::class),
                $c->get(ReportsView::class)
            )
        );

        $container->singleton(SettingsView::class, static fn (): SettingsView => new SettingsView());

        // Reads the current settings and the read-only system facts; the write is
        // a separate POST. Config is Core, so no Application service stands in the
        // path — there is no aggregate to protect and no rule to orchestrate.
        $container->singleton(
            SettingsScreen::class,
            static fn (Container $c): SettingsScreen => new SettingsScreen(
                $c->get(Config::class),
                $c->get(SchemaUpdaterInterface::class),
                $c->get(BranchService::class),
                $c->get(SettingsView::class),
                $c->get(FlashNotices::class)
            )
        );

        // The one writing screen in this group: it validates and persists to
        // Config behind a nonce and MANAGE_SETTINGS.
        $container->singleton(
            SettingsController::class,
            static fn (Container $c): SettingsController => new SettingsController(
                $c->get(Config::class),
                $c->get(FlashNotices::class)
            )
        );

        $container->singleton(
            AppScreen::class,
            static fn (Container $c): AppScreen => new AppScreen(
                $c->get(Plugin::class),
                $c->get(BranchRepositoryInterface::class)
            )
        );

        $container->singleton(
            AdminMenu::class,
            static fn (Container $c): AdminMenu => new AdminMenu(
                $c->get(AppScreen::class),
                $c->get(DashboardScreen::class),
                $c->get(BranchScreen::class),
                $c->get(ServiceScreen::class),
                $c->get(StaffScreen::class),
                $c->get(WashBayScreen::class),
                $c->get(CustomerScreen::class),
                $c->get(VehicleScreen::class),
                $c->get(BookingScreen::class),
                $c->get(ReportsScreen::class),
                $c->get(SettingsScreen::class)
            )
        );
    }

    public function boot(Container $container): void
    {
        $this->registerSubscribers($container, [
            NoticeService::class,
            AdminMenu::class,
            BranchController::class,
            ServiceController::class,
            StaffController::class,
            WashBayController::class,
            CustomerController::class,
            VehicleController::class,
            BookingController::class,
            SettingsController::class,
        ]);
    }
}
