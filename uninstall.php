<?php
/**
 * Uninstall handler.
 *
 * Runs when the operator deletes the plugin from the Plugins screen.
 *
 * DATA IS PRESERVED BY DEFAULT.
 *
 * Removal happens only when the operator has explicitly enabled
 * "delete data on uninstall". The default is off, deliberately: an accidental
 * deletion must not be an extinction-level event for a business's booking
 * history, customer list and revenue records. An operator who reinstalls finds
 * their data intact.
 *
 * Written without the plugin's autoloader. Uninstall runs in an isolated
 * request where the plugin is not loaded, so nothing from src/ can be assumed
 * available.
 *
 * @package AutoWash\Manager
 */

declare(strict_types=1);

// Only WordPress may invoke this file.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Removes all plugin data for the current site.
 *
 * @return void
 */
function autowash_uninstall_current_site(): void
{
    global $wpdb;

    $settings = get_option('autowash_settings', []);

    $shouldDelete = is_array($settings)
        && isset($settings['delete_data_on_uninstall'])
        && (bool) $settings['delete_data_on_uninstall'];

    if (!$shouldDelete) {
        // Clear only ephemeral state; business data survives.
        autowash_uninstall_clear_ephemeral();

        return;
    }

    // Child-first order so that if foreign keys are added in a later version,
    // dependent rows are removed before their parents.
    $tables = [
        'booking_items',
        'bookings',
        'vehicles',
        'customers',
        'service_items',
        'branches',
        'settings',
        'event_log',
        'logs',
    ];

    foreach ($tables as $table) {
        $name = $wpdb->prefix . 'autowash_' . $table;

        // A table identifier cannot be a bound parameter in MySQL. The value is
        // built from $wpdb->prefix plus a hard-coded literal from the list above
        // and never derives from user input; backticks are stripped as defence
        // in depth. There is no prepared form of this statement.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DROP TABLE IF EXISTS `' . str_replace('`', '', $name) . '`');
    }

    $options = [
        'autowash_settings',
        'autowash_version',
        'autowash_db_version',
        'autowash_activated_at',
        'autowash_migration_failure',
        'autowash_migration_lock',
    ];

    foreach ($options as $option) {
        delete_option($option);
    }

    autowash_uninstall_remove_roles();
    autowash_uninstall_clear_ephemeral();
}

/**
 * Removes transients and scheduled events.
 *
 * @return void
 */
function autowash_uninstall_clear_ephemeral(): void
{
    global $wpdb;

    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE %s
                OR option_name LIKE %s",
            $wpdb->esc_like('_transient_autowash_') . '%',
            $wpdb->esc_like('_transient_timeout_autowash_') . '%'
        )
    );

    foreach (['autowash_prune_logs', 'autowash_retry_notifications'] as $hook) {
        wp_clear_scheduled_hook($hook);
    }
}

/**
 * Removes custom roles and capabilities.
 *
 * @return void
 */
function autowash_uninstall_remove_roles(): void
{
    $capabilities = [
        'autowash_manage_bookings',
        'autowash_view_bookings',
        'autowash_manage_customers',
        'autowash_manage_vehicles',
        'autowash_manage_catalog',
        'autowash_manage_branches',
        'autowash_view_reports',
        'autowash_manage_settings',
    ];

    remove_role('autowash_manager');
    remove_role('autowash_staff');

    $administrator = get_role('administrator');

    if (null !== $administrator) {
        foreach ($capabilities as $capability) {
            $administrator->remove_cap($capability);
        }
    }
}

/**
 * Entry point.
 *
 * Wrapped in a function so that no loop variable is left in the global scope —
 * uninstall.php executes at global scope, where a stray $site_id would leak into
 * every subsequently loaded file.
 *
 * @return void
 */
function autowash_uninstall_run(): void
{
    if (!is_multisite()) {
        autowash_uninstall_current_site();

        return;
    }

    $site_ids = get_sites(['number' => 500, 'fields' => 'ids']);

    foreach ($site_ids as $site_id) {
        switch_to_blog((int) $site_id);

        try {
            autowash_uninstall_current_site();
        } finally {
            restore_current_blog();
        }
    }
}

autowash_uninstall_run();
