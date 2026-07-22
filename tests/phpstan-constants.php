<?php

declare(strict_types=1);

/**
 * Constant definitions for static analysis.
 *
 * These are defined at runtime by the bootstrap file before the autoloader is
 * registered, so PHPStan cannot infer them from src/. Declaring them here gives
 * the analyser correct types without weakening any rule.
 *
 * @package AutoWash\Manager
 */

define('AUTOWASH_VERSION', '0.1.0');
define('AUTOWASH_PLUGIN_FILE', __FILE__);
define('AUTOWASH_PLUGIN_DIR', __DIR__ . '/');
define('AUTOWASH_PLUGIN_URL', 'https://example.test/wp-content/plugins/autowash-manager/');
define('AUTOWASH_PLUGIN_BASENAME', 'autowash-manager/autowash-manager.php');
define('AUTOWASH_MIN_PHP', '8.2');
define('AUTOWASH_MIN_WP', '6.4');
