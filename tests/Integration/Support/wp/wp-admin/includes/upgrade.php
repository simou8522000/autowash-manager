<?php

/**
 * Minimal stand-in for the one WordPress file the migration runner requires.
 *
 * AbstractMigration::createTable() does `require_once ABSPATH .
 * 'wp-admin/includes/upgrade.php'` and then calls dbDelta(). That single line is
 * the only thing tying migrations to WordPress. The integration suite points
 * ABSPATH at the directory above this file (see tests/bootstrap.php), so the
 * require resolves here and the migrations become executable with WordPress
 * unloaded — which is what lets them be the suite's schema source instead of a
 * handwritten copy.
 *
 * The path mirrors WordPress's own layout deliberately: production still
 * resolves to the real file, because ABSPATH is only redirected under test.
 *
 * WHAT THIS IS NOT. Real dbDelta() diffs an existing table against the
 * definition and emits ALTER statements. This does not, and must not pretend
 * to: every integration test starts from an empty in-memory database, so there
 * is never an existing table to diff. Modelling the diffing behaviour would mean
 * reimplementing the most intricate function in WordPress in order to exercise a
 * path the suite never takes.
 *
 * Guarded by function_exists so a genuine WordPress environment always wins.
 *
 * @package AutoWashManager\Tests
 */

declare(strict_types=1);

if (!function_exists('dbDelta')) {
    /**
     * Executes schema statements against the global $wpdb.
     *
     * @param string|list<string> $queries
     * @param bool                $execute
     *
     * @return array<string, string> Always empty; callers here ignore the result
     *                               and check the table exists instead.
     */
    function dbDelta($queries = '', $execute = true)
    {
        if (!$execute) {
            return [];
        }

        /** @var \AutoWashManager\Tests\Integration\Support\FakeWpdb $wpdb */
        $wpdb = $GLOBALS['wpdb'];

        foreach ((array) $queries as $query) {
            $wpdb->query((string) $query);
        }

        return [];
    }
}
