<?php
/**
 * Plugin Name:       AutoWash Manager
 * Plugin URI:        https://example.com/autowash-manager
 * Description:       Premium Car Wash Management System for WordPress — bookings, customers, vehicles and operations.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Author:            AutoWash
 * Author URI:        https://example.com
 * License:           Proprietary
 * Text Domain:       autowash-manager
 * Domain Path:       /languages
 *
 * @package AutoWash\Manager
 *
 * ---------------------------------------------------------------------------
 * IMPORTANT — DO NOT MODERNISE THIS FILE.
 *
 * This is the only file in the project that does NOT use PHP 8.2 syntax and
 * does NOT declare strict types.
 *
 * WordPress parses every active plugin's main file on every request. Parsing
 * happens before any version check can run. If this file contained PHP 8
 * syntax, a site running PHP 7.4 would receive a fatal parse error — a white
 * screen with no explanation, and no way for a non-technical operator to reach
 * the admin area to deactivate the plugin.
 *
 * Written in PHP 7.0-compatible syntax, this file parses everywhere, detects
 * the unsupported environment, and renders an actionable admin notice instead.
 *
 * Constraints for this file only:
 *   - No scalar/return type declarations, no nullable types, no union types
 *   - No arrow functions, no null-coalescing assignment (??=), no spread
 *   - No typed properties, no constructor promotion, no enums, no match
 *   - No `declare(strict_types=1)`
 *
 * Every other file in src/ is strict-typed PHP 8.2+. See ARCHITECTURE.md §9.1.
 * ---------------------------------------------------------------------------
 */

// Prevent direct file access.
if (!defined('ABSPATH')) {
    exit;
}

if (defined('AUTOWASH_VERSION')) {
    // Already loaded — a duplicate copy of the plugin is active.
    return;
}

define('AUTOWASH_VERSION', '0.1.0');
define('AUTOWASH_PLUGIN_FILE', __FILE__);
define('AUTOWASH_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('AUTOWASH_PLUGIN_URL', plugin_dir_url(__FILE__));
define('AUTOWASH_PLUGIN_BASENAME', plugin_basename(__FILE__));

define('AUTOWASH_MIN_PHP', '8.2');
define('AUTOWASH_MIN_WP', '6.4');

/**
 * Renders a dismissible-free error notice in the admin area.
 *
 * Deliberately dependency-free: this runs when the plugin has failed to boot,
 * so nothing from src/ can be assumed to exist.
 *
 * @param string $message Already-translated message text.
 * @return void
 */
function autowash_render_boot_failure_notice($message)
{
    if (!is_admin()) {
        return;
    }

    echo '<div class="notice notice-error"><p><strong>';
    echo esc_html__('AutoWash Manager', 'autowash-manager');
    echo '</strong> — ';
    echo esc_html($message);
    echo '</p></div>';
}

/**
 * Deactivates the plugin silently, without triggering a redirect.
 *
 * @return void
 */
function autowash_self_deactivate()
{
    if (!function_exists('deactivate_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    deactivate_plugins(AUTOWASH_PLUGIN_BASENAME, true);

    // Suppress the "Plugin activated" notice that would otherwise be misleading.
    if (isset($_GET['activate'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        unset($_GET['activate']);
    }
}

/**
 * Verifies the runtime environment and returns a failure message, or an empty
 * string when the environment is supported.
 *
 * @return string
 */
function autowash_check_environment()
{
    global $wp_version;

    if (version_compare(PHP_VERSION, AUTOWASH_MIN_PHP, '<')) {
        return sprintf(
            /* translators: 1: required PHP version, 2: current PHP version */
            __(
                'requires PHP %1$s or higher. This site is running PHP %2$s. Please ask your hosting provider to upgrade PHP.',
                'autowash-manager'
            ),
            AUTOWASH_MIN_PHP,
            PHP_VERSION
        );
    }

    if (version_compare($wp_version, AUTOWASH_MIN_WP, '<')) {
        return sprintf(
            /* translators: 1: required WordPress version, 2: current WordPress version */
            __(
                'requires WordPress %1$s or higher. This site is running WordPress %2$s. Please update WordPress.',
                'autowash-manager'
            ),
            AUTOWASH_MIN_WP,
            $wp_version
        );
    }

    if (!file_exists(AUTOWASH_PLUGIN_DIR . 'vendor/autoload.php')) {
        return __(
            'is missing its dependencies and cannot start. If this copy was installed from source, run "composer install" in the plugin directory. Otherwise please reinstall the plugin.',
            'autowash-manager'
        );
    }

    return '';
}

/**
 * Boots the plugin, or fails safely with an admin notice.
 *
 * @return void
 */
function autowash_bootstrap()
{
    $failure = autowash_check_environment();

    if ('' !== $failure) {
        add_action('admin_notices', function () use ($failure) {
            autowash_render_boot_failure_notice($failure);
        });
        add_action('admin_init', 'autowash_self_deactivate');

        return;
    }

    require_once AUTOWASH_PLUGIN_DIR . 'vendor/autoload.php';

    \AutoWash\Manager\Core\Plugin::instance(AUTOWASH_PLUGIN_FILE)->boot();
}

/*
 * Lifecycle hooks are registered against static proxies so that the classes
 * they delegate to are only loaded once the environment has been verified.
 */
register_activation_hook(__FILE__, 'autowash_on_activation');
register_deactivation_hook(__FILE__, 'autowash_on_deactivation');

/**
 * Activation entry point.
 *
 * @param bool $network_wide Whether activation is network-wide on multisite.
 * @return void
 */
function autowash_on_activation($network_wide = false)
{
    $failure = autowash_check_environment();

    if ('' !== $failure) {
        // Refuse to activate rather than leaving a half-initialised install.
        wp_die(
            esc_html(__('AutoWash Manager ', 'autowash-manager') . $failure),
            esc_html__('Plugin activation failed', 'autowash-manager'),
            array('back_link' => true)
        );
    }

    require_once AUTOWASH_PLUGIN_DIR . 'vendor/autoload.php';

    \AutoWash\Manager\Core\Lifecycle\Activator::run((bool) $network_wide);
}

/**
 * Deactivation entry point.
 *
 * @return void
 */
function autowash_on_deactivation()
{
    if (!file_exists(AUTOWASH_PLUGIN_DIR . 'vendor/autoload.php')) {
        return;
    }

    require_once AUTOWASH_PLUGIN_DIR . 'vendor/autoload.php';

    \AutoWash\Manager\Core\Lifecycle\Deactivator::run();
}

autowash_bootstrap();
