<?php

declare(strict_types=1);

namespace AutoWash\Manager\Database\Schema;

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
     * Table name fragments, without the WordPress prefix or the `autowash_` marker.
     */
    public const BRANCHES      = 'branches';
    public const CUSTOMERS     = 'customers';
    public const VEHICLES      = 'vehicles';
    public const SERVICE_ITEMS = 'service_items';
    public const BOOKINGS      = 'bookings';
    public const BOOKING_ITEMS = 'booking_items';
    public const SETTINGS      = 'settings';
    public const LOGS          = 'logs';
    public const EVENT_LOG     = 'event_log';

    /**
     * Namespace marker inserted between the WordPress prefix and the table name.
     */
    private const MARKER = 'autowash_';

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

    public static function settings(): string
    {
        return self::name(self::SETTINGS);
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

    public static function serviceItems(): string
    {
        return self::name(self::SERVICE_ITEMS);
    }

    public static function bookings(): string
    {
        return self::name(self::BOOKINGS);
    }

    public static function bookingItems(): string
    {
        return self::name(self::BOOKING_ITEMS);
    }

    /**
     * Every table the plugin owns.
     *
     * Consumed by the uninstaller and by the diagnostics screen. A table added
     * to the constants above but omitted here would survive an opted-in
     * uninstall, so the list is deliberately exhaustive.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::name(self::BOOKING_ITEMS),
            self::name(self::BOOKINGS),
            self::name(self::VEHICLES),
            self::name(self::CUSTOMERS),
            self::name(self::SERVICE_ITEMS),
            self::name(self::BRANCHES),
            self::name(self::SETTINGS),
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
