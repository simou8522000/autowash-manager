<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Support;

use RuntimeException;

/**
 * Rewrites this project's CREATE TABLE statements for SQLite execution.
 *
 * WHY THIS EXISTS. The integration suite used to carry a second, handwritten
 * copy of every table — SQLite DDL that mirrored each migration by hand and
 * could drift from it silently. The migrations are now the only schema
 * definition in the project, which means their MySQL DDL has to run on the
 * engine the suite actually uses.
 *
 * DELIBERATELY NOT A SQL PARSER. It understands exactly the constructs the
 * migrations in this repository use, and refuses anything else by throwing.
 * That refusal is the design: a migration introducing a column type or key form
 * this does not handle should fail loudly in the test suite, not be quietly
 * approximated into something that behaves differently from production.
 *
 * It assumes what every migration here already does — one column or key
 * definition per line. That is a constraint on the input, enforced by throwing
 * on any line it cannot classify, rather than a heuristic.
 *
 * The four real dialect gaps it closes:
 *
 *   1. AUTO_INCREMENT. SQLite requires the exact form INTEGER PRIMARY KEY
 *      AUTOINCREMENT, declared inline on the column, and rejects a separate
 *      PRIMARY KEY clause naming that same column.
 *   2. Inline KEY / UNIQUE KEY. SQLite has no inline index syntax; indexes must
 *      be separate CREATE INDEX statements.
 *   3. INDEX NAMESPACE. MySQL scopes index names to a table, SQLite to the whole
 *      database. `idx_branch_name` legitimately exists on both the customers and
 *      services tables, so names are prefixed with the table to keep them
 *      unique. This is the one difference that would otherwise surface as a
 *      baffling "index already exists" on the second migration.
 *   4. Table options. ENGINE and the charset clause have no SQLite equivalent
 *      and are dropped — the engine is asserted separately, against MySQL.
 */
final class SqliteSchemaTranslator
{
    /**
     * MySQL column types used anywhere in this project's migrations, mapped to
     * SQLite storage classes. Anything absent is rejected rather than guessed.
     *
     * @var array<string, string>
     */
    private const TYPE_MAP = [
        'BIGINT'   => 'INTEGER',
        'INT'      => 'INTEGER',
        'SMALLINT' => 'INTEGER',
        'TINYINT'  => 'INTEGER',
        'VARCHAR'  => 'TEXT',
        'CHAR'     => 'TEXT',
        'TEXT'     => 'TEXT',
        'LONGTEXT' => 'TEXT',
        'DATETIME' => 'TEXT',
    ];

    /**
     * Translates one CREATE TABLE statement into the statements SQLite needs.
     *
     * @return list<string> The table, then one statement per index.
     *
     * @throws RuntimeException On any construct this translator does not model.
     */
    public function translate(string $createTable): array
    {
        $table = $this->tableName($createTable);
        $body  = $this->tableBody($createTable);

        $columns          = [];
        $indexes          = [];
        $primaryKey       = [];
        $autoIncrementCol = null;

        foreach ($this->definitions($body) as $definition) {
            if (1 === preg_match('/^PRIMARY\s+KEY\s*\((.+)\)$/i', $definition, $m)) {
                $primaryKey = $this->columnList($m[1]);

                continue;
            }

            if (1 === preg_match('/^(UNIQUE\s+)?KEY\s+(\w+)\s*\((.+)\)$/i', $definition, $m)) {
                $indexes[] = sprintf(
                    'CREATE %sINDEX %s ON `%s` (%s)',
                    '' !== trim($m[1]) ? 'UNIQUE ' : '',
                    $table . '_' . $m[2],
                    $table,
                    implode(', ', $this->columnList($m[3]))
                );

                continue;
            }

            [$name, $sql, $isAutoIncrement] = $this->column($definition);

            if ($isAutoIncrement) {
                $autoIncrementCol = $name;
            }

            $columns[] = $sql;
        }

        if ($columns === []) {
            throw new RuntimeException(sprintf('No columns found in the definition of "%s".', $table));
        }

        $columns = [...$columns, ...$this->primaryKeyClause($table, $primaryKey, $autoIncrementCol)];

        return [
            sprintf("CREATE TABLE `%s` (\n    %s\n)", $table, implode(",\n    ", $columns)),
            ...$indexes,
        ];
    }

    /**
     * Rewrites `ALTER TABLE … ADD COLUMN` for SQLite.
     *
     * SQLite accepts one added column per statement and does not understand
     * MySQL's type names or a COLLATE clause naming a MySQL collation. The
     * column definition therefore goes through exactly the same translation as a
     * column inside CREATE TABLE, so a type this translator refuses is refused
     * wherever it appears.
     *
     * @throws RuntimeException On any construct this translator does not model.
     */
    public function translateAddColumn(string $alter): string
    {
        $matched = preg_match(
            '/^\s*ALTER\s+TABLE\s+`?([^`\s]+)`?\s+ADD\s+COLUMN\s+`?(\w+)`?\s+(.+?)\s*$/is',
            $alter,
            $m
        );

        if (1 !== $matched) {
            throw new RuntimeException(sprintf('Cannot classify statement: "%s".', $alter));
        }

        [, $table, $column, $definition] = $m;

        [, $sql] = $this->column(sprintf('%s %s', $column, rtrim($definition, ';')));

        return sprintf('ALTER TABLE `%s` ADD COLUMN %s', $table, $sql);
    }

    /**
     * Whether a statement is something this translator should handle.
     */
    public static function isCreateTable(string $sql): bool
    {
        return 1 === preg_match('/^\s*CREATE\s+TABLE\s/i', $sql);
    }

    public static function isAddColumn(string $sql): bool
    {
        return 1 === preg_match('/^\s*ALTER\s+TABLE\s+.*\sADD\s+COLUMN\s/is', $sql);
    }

    /**
     * Prefixes a standalone CREATE INDEX with its table name.
     *
     * The same namespace difference that applies to keys declared inside CREATE
     * TABLE: MySQL scopes index names per table, SQLite per database. A
     * migration adding `idx_branch_name_comparable` to two tables is valid
     * MySQL and a collision here.
     *
     * @throws RuntimeException
     */
    public function translateCreateIndex(string $sql): string
    {
        $matched = preg_match(
            '/^\s*CREATE\s+(UNIQUE\s+)?INDEX\s+`?(\w+)`?\s+ON\s+`?([^`\s(]+)`?\s*\((.+)\)\s*$/is',
            $sql,
            $m
        );

        if (1 !== $matched) {
            throw new RuntimeException(sprintf('Cannot classify statement: "%s".', $sql));
        }

        [, $unique, $index, $table, $columns] = $m;

        return sprintf(
            'CREATE %sINDEX %s ON `%s` (%s)',
            '' !== trim($unique) ? 'UNIQUE ' : '',
            $table . '_' . $index,
            $table,
            implode(', ', $this->columnList($columns))
        );
    }

    public static function isCreateIndex(string $sql): bool
    {
        return 1 === preg_match('/^\s*CREATE\s+(UNIQUE\s+)?INDEX\s/i', $sql);
    }

    // -----------------------------------------------------------------------

    /**
     * @throws RuntimeException
     */
    private function tableName(string $sql): string
    {
        $open = strpos($sql, '(');

        if (false === $open) {
            throw new RuntimeException('CREATE TABLE statement has no column list.');
        }

        $name = trim(substr($sql, 0, $open));
        $name = (string) preg_replace('/^\s*CREATE\s+TABLE\s+/i', '', $name);

        return trim(str_replace('`', '', $name));
    }

    /**
     * The text between the outermost parentheses.
     *
     * strrpos is correct rather than lazy: the body itself contains parentheses
     * (type widths, index column lists), and the table options that follow the
     * closing parenthesis never do.
     *
     * @throws RuntimeException
     */
    private function tableBody(string $sql): string
    {
        $open  = strpos($sql, '(');
        $close = strrpos($sql, ')');

        if (false === $open || false === $close || $close <= $open) {
            throw new RuntimeException('CREATE TABLE statement is not parseable.');
        }

        return substr($sql, $open + 1, $close - $open - 1);
    }

    /**
     * One definition per line, trailing commas removed, blanks dropped.
     *
     * @return list<string>
     */
    private function definitions(string $body): array
    {
        $definitions = [];

        foreach (explode("\n", $body) as $line) {
            $line = trim(rtrim(trim($line), ','));

            if ('' !== $line) {
                $definitions[] = $line;
            }
        }

        return $definitions;
    }

    /**
     * @return array{0: string, 1: string, 2: bool} Name, SQLite definition, whether auto-increment.
     *
     * @throws RuntimeException
     */
    private function column(string $definition): array
    {
        $matched = preg_match(
            '/^(\w+)\s+([A-Za-z]+)(?:\(\d+\))?(?:\s+UNSIGNED)?\s*(.*)$/i',
            $definition,
            $m
        );

        if (1 !== $matched) {
            throw new RuntimeException(
                sprintf('Cannot classify schema definition: "%s".', $definition)
            );
        }

        [, $name, $type, $modifiers] = $m;

        $sqliteType = self::TYPE_MAP[strtoupper($type)] ?? null;

        if (null === $sqliteType) {
            throw new RuntimeException(
                sprintf(
                    'Column "%s" uses type "%s", which this translator does not model. '
                    . 'Add it to TYPE_MAP deliberately rather than letting it be approximated.',
                    $name,
                    $type
                )
            );
        }

        // A COLLATE clause names a MySQL collation SQLite has never heard of.
        // Dropping it is correct rather than lossy: the only collation this
        // project states explicitly is utf8mb4_bin, and byte-exact comparison is
        // already SQLite's default for TEXT.
        $modifiers = trim((string) preg_replace('/\s*COLLATE\s+\S+/i', '', $modifiers));

        if (1 === preg_match('/\bAUTO_INCREMENT\b/i', $modifiers)) {
            // SQLite accepts this exact phrasing and nothing looser: the type
            // must be INTEGER (not BIGINT) and the key must be inline.
            return [$name, sprintf('`%s` INTEGER PRIMARY KEY AUTOINCREMENT', $name), true];
        }

        return [
            $name,
            trim(sprintf('`%s` %s %s', $name, $sqliteType, $modifiers)),
            false,
        ];
    }

    /**
     * The PRIMARY KEY clause, if one is still needed.
     *
     * An auto-increment column already carries its key inline, and repeating it
     * here is a syntax error in SQLite — so the clause is dropped in the case
     * every table in this project actually uses.
     *
     * @param list<string> $primaryKey
     *
     * @return list<string>
     *
     * @throws RuntimeException
     */
    private function primaryKeyClause(string $table, array $primaryKey, ?string $autoIncrementCol): array
    {
        if ($primaryKey === []) {
            return [];
        }

        if (null === $autoIncrementCol) {
            return [sprintf('PRIMARY KEY (%s)', implode(', ', $primaryKey))];
        }

        if ($primaryKey === [$autoIncrementCol]) {
            return [];
        }

        throw new RuntimeException(
            sprintf(
                'Table "%s" declares an auto-increment column ("%s") and a primary key over other '
                . 'columns (%s). SQLite cannot express that, and no migration in this project needs it.',
                $table,
                $autoIncrementCol,
                implode(', ', $primaryKey)
            )
        );
    }

    /**
     * @return list<string>
     */
    private function columnList(string $columns): array
    {
        $names = [];

        foreach (explode(',', $columns) as $column) {
            $column = trim(str_replace('`', '', $column));

            if ('' !== $column) {
                $names[] = $column;
            }
        }

        return $names;
    }
}
