<?php

declare(strict_types=1);

/**
 * Minimal WordPress function and class shims for the integration suite.
 *
 * These let the real repository, seeder and config run against a real SQLite
 * database with no WordPress installed. Every definition is guarded, so if the
 * suite is ever run inside a genuine WordPress test environment the real
 * implementations win.
 *
 * Scope is deliberately tiny: only what the Branch slice actually calls. This is
 * not a WordPress emulator, and it must not grow into one.
 *
 * @package AutoWashManager\Tests
 */

/*
 * Result-format constants wpdb consumers pass to get_row / get_results.
 * WordPress defines these in wp-includes; the values are their own names.
 */
if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}
if (!defined('ARRAY_N')) {
    define('ARRAY_N', 'ARRAY_N');
}

if (!class_exists('wpdb')) {
    /**
     * Base class so the repository's `wpdb` type-hint is satisfied. The real
     * behaviour is supplied by FakeWpdb, which extends this. Kept empty so
     * FakeWpdb is free to declare exactly the surface it needs.
     */
    class wpdb // phpcs:ignore
    {
    }
}

/**
 * In-memory option store backing get_option/update_option/add_option.
 *
 * @var array<string, mixed>
 */
$GLOBALS['awm_test_options'] = [];

if (!function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed
    {
        return $GLOBALS['awm_test_options'][$name] ?? $default;
    }
}

if (!function_exists('update_option')) {
    function update_option(string $name, mixed $value, mixed $autoload = null): bool
    {
        $GLOBALS['awm_test_options'][$name] = $value;

        return true;
    }
}

if (!function_exists('add_option')) {
    function add_option(string $name, mixed $value = '', string $deprecated = '', mixed $autoload = 'yes'): bool
    {
        if (array_key_exists($name, $GLOBALS['awm_test_options'])) {
            return false;
        }

        $GLOBALS['awm_test_options'][$name] = $value;

        return true;
    }
}

if (!function_exists('delete_option')) {
    function delete_option(string $name): bool
    {
        unset($GLOBALS['awm_test_options'][$name]);

        return true;
    }
}

if (!function_exists('wp_timezone_string')) {
    function wp_timezone_string(): string
    {
        return $GLOBALS['awm_test_timezone'] ?? 'UTC';
    }
}

if (!function_exists('get_bloginfo')) {
    function get_bloginfo(string $show = ''): string
    {
        return $GLOBALS['awm_test_blogname'] ?? 'Test Wash';
    }
}

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $flags = 0, int $depth = 512): string|false
    {
        return json_encode($data, $flags, $depth);
    }
}
