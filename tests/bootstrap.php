<?php

/**
 * PHPUnit bootstrap.
 *
 * Unit tests run with WordPress NOT loaded. That is the enforcement mechanism
 * for the Clean Architecture rule in ARCHITECTURE.md §2.1: if a Domain or
 * Application test cannot run here, the code under test is in the wrong layer.
 *
 * A small number of WordPress functions are stubbed below — only those reached
 * incidentally by otherwise framework-free code (wp_json_encode, do_action).
 * Resist growing this list. Every stub added is a signal that framework
 * knowledge is leaking somewhere it should not, and the correct fix is nearly
 * always to move the dependency behind an interface rather than to stub more.
 *
 * @package AutoWashManager
 */

declare(strict_types=1);

$autoloader = dirname(__DIR__) . '/vendor/autoload.php';

if (!file_exists($autoloader)) {
    fwrite(
        STDERR,
        'Composer dependencies are not installed. Run "composer install" first.' . PHP_EOL
    );

    exit(1);
}

require_once $autoloader;

/*
 * ABSPATH points at a directory holding the single WordPress file the migration
 * runner requires (wp-admin/includes/upgrade.php, for dbDelta). That redirect is
 * what allows the integration suite to execute the real migrations — making them
 * the one schema definition in the project — without a WordPress installation.
 *
 * Nothing else in the codebase reads ABSPATH, and production is unaffected:
 * WordPress defines it long before the plugin loads.
 */
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/Integration/Support/wp/');
}

if (!defined('AWM_VERSION')) {
    define('AWM_VERSION', '1.0.0');
}

if (!defined('AWM_PLUGIN_FILE')) {
    define('AWM_PLUGIN_FILE', dirname(__DIR__) . '/autowash-manager.php');
}

if (!function_exists('wp_json_encode')) {
    /**
     * Minimal stand-in for the WordPress JSON encoder.
     *
     * @param mixed $data
     * @param int   $flags
     * @param int   $depth
     * @return string|false
     */
    function wp_json_encode($data, $flags = 0, $depth = 512)
    {
        return json_encode($data, $flags, $depth);
    }
}

if (!function_exists('__')) {
    /**
     * Pass-through translation stub.
     *
     * @param string $text
     * @param string $domain
     * @return string
     */
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

/*
 * Integration-suite support: the base `wpdb` class and a handful of WordPress
 * function shims. Loaded here rather than in a test's setUp() because
 * FakeWpdb extends wpdb and is autoloaded before any setUp() runs, so the base
 * class must already exist.
 *
 * Everything in the shim is guarded by function_exists / class_exists, so it is
 * inert for the Unit suite, which never references any of it. This deliberately
 * does not expand the set of WordPress functions the Domain or Application
 * layers rely on — those layers still run with nothing from WordPress, which is
 * what the Unit suite proves.
 */
require_once __DIR__ . '/Integration/Support/wp-functions.php';
