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
 * Uninstall runs in an isolated request where the plugin is not booted, so
 * nothing from src/ can be assumed to have been loaded. The Composer autoloader
 * is therefore loaded explicitly, and only for one purpose: to read
 * Schema\Tables, which is the single source of truth for which tables the plugin
 * owns.
 *
 * WHY THAT MATTERS. This file previously carried its own copy of the table list.
 * The two drifted: it dropped `service_items`, a table that has never existed,
 * while `services`, `staff` and `wash_bays` were absent and survived an opted-in
 * deletion — leaving staff names and phone numbers on disk after an operator had
 * explicitly asked for their data to be removed. A second list of the same facts
 * is the defect; deriving from one is the fix.
 *
 * Nothing else here needs the plugin: option names, capability names and hook
 * names are literals belonging to this file's own job, not a schema registry.
 *
 * @package AutoWashManager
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

    foreach (awm_uninstall_owned_tables() as $name) {
        // A table identifier cannot be a bound parameter in MySQL. The value
        // comes from Schema\Tables — $wpdb->prefix plus a class constant — and
        // never derives from user input; backticks are stripped as defence in
        // depth. There is no prepared form of this statement.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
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
 * Every table the plugin owns, in the order they must be dropped.
 *
 * Read from Schema\Tables rather than restated here. That class already has to
 * be correct — every migration and every repository resolves its table name
 * through it — so it is the only description of table ownership that cannot be
 * wrong without the plugin itself failing.
 *
 * WHEN THE AUTOLOADER IS ABSENT, NOTHING IS DROPPED, and that is correct rather
 * than a gap: the bootstrap refuses to start without vendor/autoload.php, so an
 * installation missing it has never activated, never migrated, and has no tables
 * to remove. Guessing a list in that situation would mean reintroducing the
 * second list this function exists to eliminate — and guessing by pattern
 * (`{prefix}awm_%`) would risk dropping an operator's manual backup copy, which
 * is the opposite of what a file built around data preservation should do.
 *
 * @return list<string>
 */
function awm_uninstall_owned_tables(): array
{
    $autoloader = __DIR__ . '/vendor/autoload.php';

    if (!file_exists($autoloader)) {
        return [];
    }

    require_once $autoloader;

    return \AutoWashManager\Database\Schema\Tables::all();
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

/**
 * Entry point.
 *
 * Wrapped in a function so that no loop variable is left in the global scope —
 * uninstall.php executes at global scope, where a stray $site_id would leak into
 * every subsequently loaded file.
 *
 * @return void
 */
function awm_uninstall_run(): void
{
    if (!is_multisite()) {
        awm_uninstall_current_site();

        return;
    }

    $site_ids = get_sites(['number' => 500, 'fields' => 'ids']);

    foreach ($site_ids as $site_id) {
        switch_to_blog((int) $site_id);

        try {
            awm_uninstall_current_site();
        } finally {
            restore_current_blog();
        }
    }
}

awm_uninstall_run();
