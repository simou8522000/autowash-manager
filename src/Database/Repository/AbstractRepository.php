<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Repository;

use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Shared\Pagination;
use wpdb;

/**
 * Shared persistence mechanics for every repository.
 *
 * SCOPE, DELIBERATELY NARROW. This class does five things: run queries, hydrate
 * rows, paginate, apply branch scoping, and offer a few write helpers. It holds
 * no business logic and knows nothing about any particular entity. Every method
 * that would need to know what a Branch or a Customer is belongs in the
 * concrete repository.
 *
 * The temptation with a base class like this is to grow it — a findBySomething
 * here, a domain rule there — until it becomes the place logic hides from
 * review. The narrow scope is the feature.
 *
 * BRANCH SCOPING IS OPT-OUT, NOT OPT-IN. `scopedWhere()` adds the branch
 * condition by default; reading across branches requires calling the explicitly
 * named `unscopedWhere()`. This ordering matters: an unscoped query in a
 * multi-branch install leaks one location's customers to another, so the safe
 * path has to be the path a developer takes without thinking. Making the unsafe
 * one require a differently-named method means it shows up in a diff.
 *
 * SQL PORTABILITY. Statements here stay within the subset MySQL and SQLite
 * share, so the integration suite can exercise real SQL without a MySQL server.
 * That constraint costs nothing today — no query in this project needs a
 * vendor-specific construct — and is documented in docs/modules/branch.md.
 *
 * @template TEntity of object
 */
abstract class AbstractRepository
{
    public function __construct(
        protected readonly wpdb $wpdb,
        protected readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The fully-prefixed table this repository reads and writes.
     */
    abstract protected function table(): string;

    /**
     * Builds an entity from a raw database row.
     *
     * wpdb returns every column as a string, so implementations must convert
     * rather than assume types.
     *
     * @param array<string, mixed> $row
     *
     * @return TEntity
     */
    abstract protected function hydrate(array $row): object;

    /**
     * The column carrying the branch reference, or null when the table has none.
     *
     * The branches table itself returns null — a branch is not scoped to a
     * branch. Every other table in the project overrides nothing and inherits
     * 'branch_id' (ADR-008).
     */
    protected function branchColumn(): ?string
    {
        return 'branch_id';
    }

    // -----------------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------------

    /**
     * Fetches a single row, or null.
     *
     * @param list<scalar> $params
     *
     * @return array<string, mixed>|null
     */
    protected function fetchRow(string $whereSql, array $params): ?array
    {
        $sql = sprintf(
            'SELECT * FROM %s WHERE %s LIMIT 1',
            $this->quotedTable(),
            $whereSql
        );

        /** @var array<string, mixed>|null $row */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        $row = $this->wpdb->get_row($this->prepare($sql, $params), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /**
     * Fetches a single entity, or null.
     *
     * @param list<scalar> $params
     *
     * @return TEntity|null
     */
    protected function fetchEntity(string $whereSql, array $params): ?object
    {
        $row = $this->fetchRow($whereSql, $params);

        return null === $row ? null : $this->hydrate($row);
    }

    /**
     * Fetches a page of entities together with the total matching count.
     *
     * Two queries, deliberately. COUNT(*) on a large table is not free, but
     * neither is loading every row to count them in PHP, and the latter also
     * exhausts memory. The count is a separate, indexable query.
     *
     * @param list<scalar> $params
     *
     * @return array{items: list<TEntity>, total: int}
     */
    protected function fetchPage(
        string $whereSql,
        array $params,
        string $orderBySql,
        Pagination $pagination,
    ): array {
        $sql = sprintf(
            'SELECT * FROM %s WHERE %s ORDER BY %s LIMIT %%d OFFSET %%d',
            $this->quotedTable(),
            $whereSql,
            $orderBySql
        );

        $prepared = $this->prepare($sql, [...$params, $pagination->perPage, $pagination->offset]);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $prepared is the return of prepare().
        $rows = $this->wpdb->get_results($prepared, ARRAY_A);

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->hydrate($row);
        }

        return [
            'items' => $items,
            'total' => $this->countWhere($whereSql, $params),
        ];
    }

    /**
     * Counts rows matching a condition.
     *
     * @param list<scalar> $params
     */
    protected function countWhere(string $whereSql, array $params): int
    {
        $sql = sprintf(
            'SELECT COUNT(*) FROM %s WHERE %s',
            $this->quotedTable(),
            $whereSql
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        return (int) $this->wpdb->get_var($this->prepare($sql, $params));
    }

    /**
     * Whether any row matches.
     *
     * @param list<scalar> $params
     */
    protected function existsWhere(string $whereSql, array $params): bool
    {
        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s LIMIT 1',
            $this->quotedTable(),
            $whereSql
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- argument is already prepared by prepare().
        return null !== $this->wpdb->get_var($this->prepare($sql, $params));
    }

    // -----------------------------------------------------------------------
    // Branch scoping
    // -----------------------------------------------------------------------

    /**
     * Combines conditions and appends the branch scope. THE DEFAULT PATH.
     *
     * Passing null for the branch on a table that has a branch column is
     * treated as "no scope yet" and logged at debug level rather than silently
     * accepted, so an accidentally unscoped read is visible in a support log.
     *
     * @param list<string> $conditions
     * @param list<scalar> $params
     *
     * @return array{0: string, 1: list<scalar>}
     */
    protected function scopedWhere(array $conditions, array $params, ?BranchId $branchId): array
    {
        $column = $this->branchColumn();

        if (null !== $column && null !== $branchId) {
            $conditions[] = sprintf('`%s` = %%d', $column);
            $params[]     = $branchId->toInt();
        } elseif (null !== $column) {
            $this->logger->debug(
                'Branch-scoped table queried without a branch.',
                ['table' => $this->table()]
            );
        }

        return [$this->combine($conditions), $params];
    }

    /**
     * Combines conditions with NO branch scope. The explicit escape hatch.
     *
     * Named so that a cross-branch read is obvious in review. Use only for
     * genuinely global operations — network-wide reporting, administrative
     * tooling — never for anything reachable from a customer-facing request.
     *
     * @param list<string> $conditions
     * @param list<scalar> $params
     *
     * @return array{0: string, 1: list<scalar>}
     */
    protected function unscopedWhere(array $conditions, array $params): array
    {
        return [$this->combine($conditions), $params];
    }

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    /**
     * Inserts a row and returns the generated identifier.
     *
     * @param array<string, mixed>  $data
     * @param list<string>          $formats
     *
     * @return int|null The new ID, or null when the insert failed.
     */
    protected function insertRow(array $data, array $formats): ?int
    {
        $result = $this->wpdb->insert($this->table(), $data, $formats);

        if (false === $result) {
            $this->logger->error(
                'Insert failed.',
                ['table' => $this->table(), 'db_error' => $this->wpdb->last_error]
            );

            return null;
        }

        return (int) $this->wpdb->insert_id;
    }

    /**
     * Updates rows by primary key.
     *
     * @param array<string, mixed> $data
     * @param list<string>         $formats
     */
    protected function updateById(int $id, array $data, array $formats): bool
    {
        $result = $this->wpdb->update(
            $this->table(),
            $data,
            ['id' => $id],
            $formats,
            ['%d']
        );

        if (false === $result) {
            $this->logger->error(
                'Update failed.',
                ['table' => $this->table(), 'id' => $id, 'db_error' => $this->wpdb->last_error]
            );

            return false;
        }

        return true;
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Prepares a statement, tolerating the no-parameter case.
     *
     * wpdb::prepare() emits a notice when called with no placeholders, so a
     * condition such as "1 = 1" must bypass it.
     *
     * @param list<scalar> $params
     */
    protected function prepare(string $sql, array $params): string
    {
        if ($params === []) {
            return $sql;
        }

        // Aliased so WPCS recognises the prepare() call; the sniff detects the
        // global variable name, not an injected instance. This is THE single
        // point where SQL is prepared for every read helper above.
        $wpdb = $this->wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is a controlled template; $params are the bound values.
        return (string) $wpdb->prepare($sql, ...$params);
    }

    /**
     * @param list<string> $conditions
     */
    private function combine(array $conditions): string
    {
        if ($conditions === []) {
            return '1 = 1';
        }

        return implode(' AND ', $conditions);
    }

    /**
     * Backtick-quoted table name.
     *
     * The value comes from Tables, never from input, and backticks are stripped
     * as defence in depth. Table identifiers cannot be bound parameters.
     */
    protected function quotedTable(): string
    {
        return '`' . str_replace('`', '', $this->table()) . '`';
    }

    /**
     * Converts a nullable string column to a trimmed value or null.
     */
    protected static function nullableString(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $string = trim((string) $value);

        return '' === $string ? null : $string;
    }
}
