<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Support;

use PDO;
use wpdb;

/**
 * A wpdb-compatible adapter backed by a real PDO SQLite database.
 *
 * This is the heart of the integration suite. It is NOT a mock: every query
 * runs against a real SQL engine with real prepared statements and real
 * transactions. What it verifies is real — SQL syntax, placeholder binding,
 * column mapping, hydration round-trips, transaction rollback. What it does not
 * verify is MySQL-specific behaviour (utf8mb4 collation, exact index plans,
 * DATETIME edge cases); that gap is documented in docs/modules/branch.md and
 * tracked as technical debt for a MySQL CI service.
 *
 * Only the wpdb surface the repositories actually use is implemented. It must
 * stay that small.
 */
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- these methods override wpdb's snake_case public API and cannot be renamed.
final class FakeWpdb extends wpdb
{
    public string $prefix = 'wptest_';
    public int $insert_id = 0;
    public string $last_error = '';
    public int $rows_affected = 0;

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // SQLite honours foreign keys only when asked; harmless for this suite.
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Interpolates wpdb-style placeholders, mirroring wpdb::prepare.
     *
     * Returns a finished SQL string, exactly as wpdb does, which the caller then
     * hands to get_row/get_results/get_var/query. Values are quoted through PDO
     * so the result is safe to execute directly.
     */
    public function prepare(string $query, mixed ...$args): string
    {
        // wpdb accepts a single array of args or a variadic list.
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }

        $index = 0;

        return (string) preg_replace_callback(
            '/%[sdf]/',
            function (array $m) use (&$index, $args): string {
                $value = $args[$index] ?? null;
                ++$index;

                return match ($m[0]) {
                    '%d'    => (string) (int) $value,
                    '%f'    => (string) (float) $value,
                    default => $this->pdo->quote((string) $value),
                };
            },
            $query
        );
    }

    /**
     * @param string $output Ignored; rows are always returned associatively.
     *
     * @return array<string, mixed>|null
     */
    public function get_row(string $query, string $output = 'OBJECT', int $y = 0): ?array
    {
        $statement = $this->run($query);

        if (null === $statement) {
            return null;
        }

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get_results(string $query, string $output = 'OBJECT'): array
    {
        $statement = $this->run($query);

        if (null === $statement) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    public function get_var(string $query, int $x = 0, int $y = 0): string|int|null
    {
        $statement = $this->run($query);

        if (null === $statement) {
            return null;
        }

        $value = $statement->fetchColumn(0);

        return false === $value ? null : $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string>|string  $format
     */
    public function insert(string $table, array $data, array|string $format = []): int|false
    {
        $columns      = array_keys($data);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $quoted       = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $columns));

        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, $quoted, $placeholders);

        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute(array_values($this->normalise($data)));
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();

            return false;
        }

        $this->insert_id     = (int) $this->pdo->lastInsertId();
        $this->rows_affected = $statement->rowCount();
        $this->last_error    = '';

        return 1;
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
        $set = implode(', ', array_map(static fn (string $c): string => '`' . $c . '` = ?', array_keys($data)));
        $cond = implode(' AND ', array_map(static fn (string $c): string => '`' . $c . '` = ?', array_keys($where)));

        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, $set, $cond);

        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute([
                ...array_values($this->normalise($data)),
                ...array_values($this->normalise($where)),
            ]);
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();

            return false;
        }

        $this->rows_affected = $statement->rowCount();
        $this->last_error    = '';

        return $statement->rowCount();
    }

    public function query(string $query): int|bool
    {
        $transactional = $this->runTransactionStatement($query);

        if (null !== $transactional) {
            return $transactional;
        }

        try {
            $affected = $this->pdo->exec($query);
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();

            return false;
        }

        $this->last_error = '';

        return false === $affected ? false : $affected;
    }

    /**
     * Maps MySQL transaction statements onto PDO's native transaction API.
     *
     * WHY THIS IS NEEDED. TransactionManager issues `START TRANSACTION`, which is
     * correct MySQL but is NOT valid SQLite — SQLite spells it `BEGIN`. Passed
     * through verbatim, it raises a PDOException, no transaction ever opens, and
     * a later ROLLBACK silently does nothing. That would make every integration
     * test appear to pass while proving nothing about atomicity, which is worse
     * than failing.
     *
     * Translating here keeps the production code correct for its real target
     * (MySQL) while letting the SQLite harness genuinely exercise commit and
     * rollback.
     *
     * @return int|bool|null Null when the statement is not transactional.
     */
    private function runTransactionStatement(string $query): int|bool|null
    {
        $normalised = strtoupper(trim($query));

        $isBegin = 'START TRANSACTION' === $normalised
            || 'BEGIN' === $normalised
            || 'BEGIN TRANSACTION' === $normalised;

        if ($isBegin) {
            $this->last_error = '';

            if ($this->pdo->inTransaction()) {
                return true;
            }

            return $this->pdo->beginTransaction();
        }

        if ('COMMIT' === $normalised) {
            $this->last_error = '';

            return $this->pdo->inTransaction() ? $this->pdo->commit() : true;
        }

        if ('ROLLBACK' === $normalised) {
            $this->last_error = '';

            return $this->pdo->inTransaction() ? $this->pdo->rollBack() : true;
        }

        return null;
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    /**
     * Runs a read query, returning the statement or null on error.
     */
    private function run(string $query): ?\PDOStatement
    {
        try {
            $statement = $this->pdo->query($query);
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();

            return null;
        }

        $this->last_error = '';

        return false === $statement ? null : $statement;
    }

    /**
     * Booleans do not bind cleanly in SQLite; reduce them to integers, and leave
     * null as null.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function normalise(array $data): array
    {
        return array_map(
            static fn (mixed $v): mixed => is_bool($v) ? (int) $v : $v,
            $data
        );
    }
}
