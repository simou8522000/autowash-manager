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
 * @package AutoWash\Manager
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

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__) . '/');
}

if (!defined('AUTOWASH_VERSION')) {
    define('AUTOWASH_VERSION', '0.1.0');
}

if (!defined('AUTOWASH_PLUGIN_FILE')) {
    define('AUTOWASH_PLUGIN_FILE', dirname(__DIR__) . '/autowash-manager.php');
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
