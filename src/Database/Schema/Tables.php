<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Schema;

/**
 * Single source of truth for table names.
 *
 * Every table name in the codebase resolves through this class. Nothing else may
 * concatenate `$wpdb->prefix` with a literal — a hard-coded name is invisible to
 * a rename and, worse, is the shape of a SQL injection when the literal comes
 * from anywhere dynamic.
 *
 * `$wpdb->prefix` is used rather than `base_prefix` so that a multisite network
 * gives each site its own data by default. A franchise wanting shared data
 * across sites is served by the branch model (ADR-008), not by table sharing.
 */
final class Tables
{
    /**
     * Table name fragments, without the WordPress prefix or the `awm_` marker.
     */
    public const BRANCHES      = 'branches';
    public const CUSTOMERS     = 'customers';
    public const VEHICLES      = 'vehicles';
    public const STAFF         = 'staff';
    public const SERVICES      = 'services';
    public const WASH_BAYS     = 'wash_bays';
    public const BOOKINGS      = 'bookings';
    public const BOOKING_ITEMS = 'booking_items';
    public const PAYMENTS      = 'payments';
    public const INVENTORY     = 'inventory';
    public const LOYALTY       = 'loyalty_accounts';
    public const COUPONS       = 'coupons';
    public const REVIEWS       = 'reviews';
    public const LOGS          = 'logs';
    public const EVENT_LOG     = 'event_log';

    /**
     * Namespace marker inserted between the WordPress prefix and the table name.
     */
    private const MARKER = 'awm_';

    /**
     * Resolves a fully-prefixed table name.
     *
     * @param string $table One of the class constants.
     */
    public static function name(string $table): string
    {
        global $wpdb;

        return $wpdb->prefix . self::MARKER . $table;
    }

    public static function logs(): string
    {
        return self::name(self::LOGS);
    }

    public static function eventLog(): string
    {
        return self::name(self::EVENT_LOG);
    }

    public static function branches(): string
    {
        return self::name(self::BRANCHES);
    }

    public static function customers(): string
    {
        return self::name(self::CUSTOMERS);
    }

    public static function vehicles(): string
    {
        return self::name(self::VEHICLES);
    }

    public static function staff(): string
    {
        return self::name(self::STAFF);
    }

    public static function services(): string
    {
        return self::name(self::SERVICES);
    }

    public static function washBays(): string
    {
        return self::name(self::WASH_BAYS);
    }

    public static function bookings(): string
    {
        return self::name(self::BOOKINGS);
    }

    public static function bookingItems(): string
    {
        return self::name(self::BOOKING_ITEMS);
    }

    public static function payments(): string
    {
        return self::name(self::PAYMENTS);
    }

    public static function inventory(): string
    {
        return self::name(self::INVENTORY);
    }

    public static function loyaltyAccounts(): string
    {
        return self::name(self::LOYALTY);
    }

    public static function coupons(): string
    {
        return self::name(self::COUPONS);
    }

    public static function reviews(): string
    {
        return self::name(self::REVIEWS);
    }

    /**
     * Every table the plugin owns, child-first.
     *
     * THIS IS THE SOURCE OF TRUTH FOR TABLE OWNERSHIP. uninstall.php reads this
     * list to decide what to drop, so a table created by a migration but omitted
     * here survives an opted-in deletion — which is how three tables, one of
     * them holding staff names and phone numbers, came to be left behind while
     * the uninstaller dropped a table (`service_items`) that has never existed.
     * The uninstaller no longer keeps its own list; this is the only one.
     *
     * A migration and this list must therefore agree exactly, in both
     * directions. That equality is asserted by
     * Tests\Integration\Schema\TableRegistryIntegrationTest, which runs every
     * migration and compares what the database actually contains against what
     * this method returns.
     *
     * ORDER IS PART OF THE CONTRACT. Children precede parents so that a future
     * version declaring foreign keys can drop rows before the rows they
     * reference, without revisiting the uninstaller.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::name(self::REVIEWS),
            self::name(self::PAYMENTS),
            self::name(self::COUPONS),
            self::name(self::LOYALTY),
            self::name(self::INVENTORY),
            self::name(self::BOOKING_ITEMS),
            self::name(self::BOOKINGS),
            self::name(self::VEHICLES),
            self::name(self::CUSTOMERS),
            self::name(self::STAFF),
            self::name(self::SERVICES),
            self::name(self::WASH_BAYS),
            self::name(self::BRANCHES),
            self::name(self::EVENT_LOG),
            self::name(self::LOGS),
        ];
    }

    /**
     * Charset and collation clause for CREATE TABLE statements.
     *
     * Delegates to WordPress so the plugin inherits the site's configured
     * charset — typically utf8mb4, which is required for emoji and for many
     * non-Latin customer names.
     */
    public static function charsetCollate(): string
    {
        global $wpdb;

        return $wpdb->get_charset_collate();
    }
}
