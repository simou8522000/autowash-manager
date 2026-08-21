<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Menu;

use AutoWashManager\Admin\App\AppScreen;
use AutoWashManager\Admin\Booking\BookingScreen;
use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Admin\Customer\CustomerScreen;
use AutoWashManager\Admin\Dashboard\DashboardScreen;
use AutoWashManager\Admin\Reports\ReportsScreen;
use AutoWashManager\Admin\ServiceCatalog\ServiceScreen;
use AutoWashManager\Admin\Settings\SettingsScreen;
use AutoWashManager\Admin\Staff\StaffScreen;
use AutoWashManager\Admin\Vehicle\VehicleScreen;
use AutoWashManager\Admin\WashBay\WashBayScreen;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;

/**
 * Registers the plugin's admin menu.
 *
 * ONE TOP-LEVEL ENTRY, with screens beneath it. A car wash operator runs the
 * business from here; scattering branches, bookings and customers across
 * WordPress's existing menus would make the plugin feel like a collection of
 * unrelated settings pages.
 *
 * THE CAPABILITY IS PASSED TO WORDPRESS, and checked again in the screen.
 * add_menu_page() hides the entry from users who lack it, which is presentation,
 * not protection: the callback is still reachable by typing the URL. The check
 * inside BranchScreen is the one that actually refuses.
 *
 * The menu position places it below Comments and above the appearance block,
 * where operational plugins conventionally sit.
 */
final class AdminMenu implements SubscriberInterface
{
    /**
     * The top-level menu, and the slug every submenu attaches to.
     *
     * It is the Dashboard: an operator opens the menu onto their day's work
     * rather than onto a settings page. Branches, once the only screen and so the
     * landing, is now an ordinary submenu beneath it. Everything is parametrised
     * on this constant, so moving the parent again would be a single edit.
     */
    public const PARENT_SLUG = DashboardScreen::SLUG;

    public function __construct(
        private readonly AppScreen $app,
        private readonly DashboardScreen $dashboard,
        private readonly BranchScreen $branches,
        private readonly ServiceScreen $services,
        private readonly StaffScreen $staff,
        private readonly WashBayScreen $washBays,
        private readonly CustomerScreen $customers,
        private readonly VehicleScreen $vehicles,
        private readonly BookingScreen $bookings,
        private readonly ReportsScreen $reports,
        private readonly SettingsScreen $settings,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'admin_menu' => 'register',
        ];
    }

    public function register(): void
    {
        // The top-level entry is the Dashboard, gated on MANAGE_BOOKINGS — the
        // one operational capability the manager and front-desk staff roles both
        // hold, so the landing page is visible to everyone who runs the day. The
        // per-screen submenus keep their own, narrower capabilities below.
        add_menu_page(
            __('AutoWash Manager', 'autowash-manager'),
            __('AutoWash', 'autowash-manager'),
            Capabilities::MANAGE_BOOKINGS,
            self::PARENT_SLUG,
            [$this->dashboard, 'render'],
            'dashicons-car',
            26
        );

        // Registering a submenu with the parent's own slug renames the entry
        // WordPress creates automatically, so the list reads "Dashboard" instead
        // of repeating "AutoWash". This is what core does for Posts and Media.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Dashboard', 'autowash-manager'),
            __('Dashboard', 'autowash-manager'),
            Capabilities::MANAGE_BOOKINGS,
            self::PARENT_SLUG,
            [$this->dashboard, 'render']
        );

        // The React web app (webapp/), mounted inside wp-admin and authenticated
        // by the same WordPress session. Same capability as the Dashboard: the
        // operational landing everyone running the day can open.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Web App', 'autowash-manager'),
            __('Web App', 'autowash-manager'),
            Capabilities::MANAGE_BOOKINGS,
            AppScreen::SLUG,
            [$this->app, 'render']
        );

        // MANAGE_BRANCHES: creating and configuring locations is an owner-level
        // action, not a manager's. Branches was the landing until the dashboard
        // arrived; it is now an ordinary submenu.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Branches', 'autowash-manager'),
            __('Branches', 'autowash-manager'),
            Capabilities::MANAGE_BRANCHES,
            BranchScreen::SLUG,
            [$this->branches, 'render']
        );

        // Its own capability: a manager runs the catalogue, and MANAGE_CATALOG
        // is what the capability model already reserves for that. Reusing
        // MANAGE_BRANCHES would quietly widen who can reprice work.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Services', 'autowash-manager'),
            __('Services', 'autowash-manager'),
            Capabilities::MANAGE_CATALOG,
            ServiceScreen::SLUG,
            [$this->services, 'render']
        );

        // MANAGE_BRANCHES, reused rather than a capability of its own. A roster
        // is part of how a location is set up — who works there — and that is the
        // authority MANAGE_BRANCHES already names. Introducing MANAGE_STAFF now
        // would add a constant, a role grant and an upgrade path for a
        // distinction nobody has asked to draw; it stays an additive change if
        // delegating roster edits without branch administration ever becomes a
        // real requirement.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Staff', 'autowash-manager'),
            __('Staff', 'autowash-manager'),
            Capabilities::MANAGE_BRANCHES,
            StaffScreen::SLUG,
            [$this->staff, 'render']
        );

        // MANAGE_BRANCHES again, for the reason the roster reuses it: a bay is a
        // branch's physical capacity, so adding or decommissioning one is a
        // change to how the location is set up.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Wash Bays', 'autowash-manager'),
            __('Wash Bays', 'autowash-manager'),
            Capabilities::MANAGE_BRANCHES,
            WashBayScreen::SLUG,
            [$this->washBays, 'render']
        );

        // MANAGE_CUSTOMERS, and this one needed no compromise: the capability
        // already existed, names exactly this authority, and is already granted
        // to both the manager and the front-desk staff roles — which is right,
        // because registering a walk-in customer is the counter's job.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Customers', 'autowash-manager'),
            __('Customers', 'autowash-manager'),
            Capabilities::MANAGE_CUSTOMERS,
            CustomerScreen::SLUG,
            [$this->customers, 'render']
        );

        // MANAGE_VEHICLES, its own capability and already granted to the manager
        // and front-desk staff roles — the same clean fit MANAGE_CUSTOMERS had.
        // A car arrives with its owner, so whoever registers the one registers
        // the other.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Vehicles', 'autowash-manager'),
            __('Vehicles', 'autowash-manager'),
            Capabilities::MANAGE_VEHICLES,
            VehicleScreen::SLUG,
            [$this->vehicles, 'render']
        );

        // MANAGE_BOOKINGS, granted to the manager and front-desk staff roles.
        // Bookings sit last in the menu but are the reason the rest exists, so
        // when a dashboard arrives this is the entry it will sit beside.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Bookings', 'autowash-manager'),
            __('Bookings', 'autowash-manager'),
            Capabilities::MANAGE_BOOKINGS,
            BookingScreen::SLUG,
            [$this->bookings, 'render']
        );

        // VIEW_REPORTS, the first entry behind it: reports are the money screen,
        // held by managers and administrators but not front-desk staff, who
        // deliberately lack that grant. The capability already existed and names
        // exactly this authority.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Reports', 'autowash-manager'),
            __('Reports', 'autowash-manager'),
            Capabilities::VIEW_REPORTS,
            ReportsScreen::SLUG,
            [$this->reports, 'render']
        );

        // MANAGE_SETTINGS, admin-only and the only entry behind it: plugin
        // configuration is an owner's decision, held by neither the manager nor
        // the front-desk staff roles. It sits last, where a settings page
        // conventionally does.
        add_submenu_page(
            self::PARENT_SLUG,
            __('Settings', 'autowash-manager'),
            __('Settings', 'autowash-manager'),
            Capabilities::MANAGE_SETTINGS,
            SettingsScreen::SLUG,
            [$this->settings, 'render']
        );
    }
}
