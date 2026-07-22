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
function awm_uninstall_current_site(): void
{
    global $wpdb;

    $settings = get_option('awm_settings', []);

    $shouldDelete = is_array($settings)
        && isset($settings['delete_data_on_uninstall'])
        && (bool) $settings['delete_data_on_uninstall'];

    if (!$shouldDelete) {
        // Clear only ephemeral state; business data survives.
        awm_uninstall_clear_ephemeral();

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
        $name = $wpdb->prefix . 'awm_' . $table;

        // Identifier cannot be parameterised; the value is a hard-coded literal
        // from the list above and never derives from input.
        $wpdb->query('DROP TABLE IF EXISTS `' . str_replace('`', '', $name) . '`');
    }

    $options = [
        'awm_settings',
        'awm_version',
        'awm_db_version',
        'awm_activated_at',
        'awm_migration_failure',
        'awm_migration_lock',
    ];

    foreach ($options as $option) {
        delete_option($option);
    }

    awm_uninstall_remove_roles();
    awm_uninstall_clear_ephemeral();
}

/**
 * Removes transients and scheduled events.
 *
 * @return void
 */
function awm_uninstall_clear_ephemeral(): void
{
    global $wpdb;

    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE %s
                OR option_name LIKE %s",
            $wpdb->esc_like('_transient_awm_') . '%',
            $wpdb->esc_like('_transient_timeout_awm_') . '%'
        )
    );

    foreach (['awm_prune_logs', 'awm_retry_notifications'] as $hook) {
        wp_clear_scheduled_hook($hook);
    }
}

/**
 * Removes custom roles and capabilities.
 *
 * @return void
 */
function awm_uninstall_remove_roles(): void
{
    $capabilities = [
        'awm_manage_bookings',
        'awm_view_bookings',
        'awm_manage_customers',
        'awm_manage_vehicles',
        'awm_manage_catalog',
        'awm_manage_branches',
        'awm_view_reports',
        'awm_manage_settings',
    ];

    remove_role('awm_manager');
    remove_role('awm_staff');

    $administrator = get_role('administrator');

    if (null !== $administrator) {
        foreach ($capabilities as $capability) {
            $administrator->remove_cap($capability);
        }
    }
}

if (is_multisite()) {
    $siteIds = get_sites(['number' => 500, 'fields' => 'ids']);

    foreach ($siteIds as $siteId) {
        switch_to_blog((int) $siteId);

        try {
            awm_uninstall_current_site();
        } finally {
            restore_current_blog();
        }
    }
} else {
    awm_uninstall_current_site();
}
