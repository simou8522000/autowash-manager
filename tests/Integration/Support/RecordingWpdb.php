<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Support;

use wpdb;

/**
 * A wpdb that records statements instead of executing them.
 *
 * Used to capture the SQL the migrations hand to dbDelta() so its formatting
 * contract can be asserted without a database and without WordPress. Every
 * migration runs against this exactly as it would against a real connection —
 * the DDL is produced by the real production code path, not reconstructed.
 *
 * The read methods answer the minimum the migration runner needs to believe it
 * succeeded: tableExists() must see its table, and the engine and column checks
 * must not report a contradiction. Returning the requested table name from
 * get_var() satisfies the first; returning null for everything else means
 * assertTransactionalEngine() and columnExists() take their "cannot tell" path,
 * which is the same behaviour they have on SQLite.
 */
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- overrides wpdb's snake_case public API.
final class RecordingWpdb extends wpdb
{
    public string $prefix = 'wptest_';
    public int $insert_id = 0;
    public string $last_error = '';
    public int $rows_affected = 0;

    /** @var list<string> */
    public array $queries = [];

    public function query(string $query): int|bool
    {
        $this->queries[] = $query;

        return true;
    }

    public function prepare(string $query, mixed ...$args): string
    {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }

        $index = 0;

        return (string) preg_replace_callback(
            '/%[sdf]/',
            static function (array $m) use (&$index, $args): string {
                $value = $args[$index] ?? null;
                ++$index;

                return '%d' === $m[0] ? (string) (int) $value : "'" . (string) $value . "'";
            },
            $query
        );
    }

    /**
     * Answers a SHOW TABLES probe affirmatively and everything else with null.
     *
     * The affirmative answer is what lets createTable() proceed past its
     * existence check; null everywhere else keeps the engine and column probes
     * on their documented "cannot determine" path rather than inventing a
     * contradiction.
     */
    public function get_var(string $query, int $x = 0, int $y = 0): string|int|null
    {
        if (1 === preg_match("/SHOW TABLES LIKE\s+'([^']+)'/i", $query, $m)) {
            return str_replace('\\', '', $m[1]);
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get_results(string $query, string $output = 'OBJECT'): array
    {
        $this->queries[] = $query;

        return [];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     * @param list<string>|string  $format
     * @param list<string>|string  $whereFormat
     */
    public function update(
        string $table,
        array $data,
        array $where,
        array|string $format = [],
        array|string $whereFormat = []
    ): int|false {
        return 1;
    }

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }
}
