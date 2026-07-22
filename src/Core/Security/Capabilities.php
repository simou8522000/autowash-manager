<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Security;

/**
 * Custom capabilities and roles.
 *
 * The plugin never checks `manage_options`. That capability means "can change
 * anything about this WordPress site", and a car wash receptionist who needs to
 * confirm bookings should not be granted it. Bespoke capabilities let an
 * operator delegate exactly the authority the job requires (ARCHITECTURE.md
 * §14.4).
 *
 * Capabilities are branch-aware in intent: the constants below name the action,
 * and the branch a user may act within is resolved separately. That is what
 * allows a per-branch manager role to be introduced later without renaming a
 * single capability (ADR-008).
 */
final class Capabilities
{
    public const MANAGE_BOOKINGS  = 'autowash_manage_bookings';
    public const VIEW_BOOKINGS    = 'autowash_view_bookings';
    public const MANAGE_CUSTOMERS = 'autowash_manage_customers';
    public const MANAGE_VEHICLES  = 'autowash_manage_vehicles';
    public const MANAGE_CATALOG   = 'autowash_manage_catalog';
    public const MANAGE_BRANCHES  = 'autowash_manage_branches';
    public const VIEW_REPORTS     = 'autowash_view_reports';
    public const MANAGE_SETTINGS  = 'autowash_manage_settings';

    public const ROLE_MANAGER = 'autowash_manager';
    public const ROLE_STAFF   = 'autowash_staff';

    /**
     * Every capability the plugin defines.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::MANAGE_BOOKINGS,
            self::VIEW_BOOKINGS,
            self::MANAGE_CUSTOMERS,
            self::MANAGE_VEHICLES,
            self::MANAGE_CATALOG,
            self::MANAGE_BRANCHES,
            self::VIEW_REPORTS,
            self::MANAGE_SETTINGS,
        ];
    }

    /**
     * Capabilities granted to the branch manager role.
     *
     * A manager runs a location: everything except creating new branches, which
     * is an owner-level decision with commercial consequences.
     *
     * @return list<string>
     */
    public static function managerCapabilities(): array
    {
        return [
            self::MANAGE_BOOKINGS,
            self::VIEW_BOOKINGS,
            self::MANAGE_CUSTOMERS,
            self::MANAGE_VEHICLES,
            self::MANAGE_CATALOG,
            self::VIEW_REPORTS,
        ];
    }

    /**
     * Capabilities granted to front-desk staff.
     *
     * Deliberately narrow: staff handle the day's work. They cannot change
     * pricing, cannot read revenue reports, and cannot alter settings.
     *
     * @return list<string>
     */
    public static function staffCapabilities(): array
    {
        return [
            self::VIEW_BOOKINGS,
            self::MANAGE_BOOKINGS,
            self::MANAGE_CUSTOMERS,
            self::MANAGE_VEHICLES,
        ];
    }

    /**
     * Creates roles and grants capabilities. Called on activation.
     */
    public static function install(): void
    {
        add_role(
            self::ROLE_MANAGER,
            __('Car Wash Manager', 'autowash-manager'),
            array_merge(
                ['read' => true],
                array_fill_keys(self::managerCapabilities(), true)
            )
        );

        add_role(
            self::ROLE_STAFF,
            __('Car Wash Staff', 'autowash-manager'),
            array_merge(
                ['read' => true],
                array_fill_keys(self::staffCapabilities(), true)
            )
        );

        // The site administrator receives everything, including branch management.
        $administrator = get_role('administrator');

        if (null !== $administrator) {
            foreach (self::all() as $capability) {
                $administrator->add_cap($capability);
            }
        }
    }

    /**
     * Removes roles and capabilities. Called only on opted-in uninstall.
     *
     * Never called on deactivation: an operator who deactivates to troubleshoot
     * must not find their staff accounts stripped of access on reactivation.
     */
    public static function uninstall(): void
    {
        remove_role(self::ROLE_MANAGER);
        remove_role(self::ROLE_STAFF);

        $administrator = get_role('administrator');

        if (null !== $administrator) {
            foreach (self::all() as $capability) {
                $administrator->remove_cap($capability);
            }
        }
    }
}
