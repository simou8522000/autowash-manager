<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Schema;

use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Provider\DatabaseProvider;
use AutoWashManager\Database\Migration\MigrationRegistry;
use AutoWashManager\Tests\Integration\Support\RecordingWpdb;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The statements handed to dbDelta() satisfy its documented requirements.
 *
 * WHY THIS IS A CONTRACT TEST AND NOT AN EXECUTION TEST. Real dbDelta() ships
 * inside WordPress, and neither the unit nor the integration suite has WordPress
 * loaded — the harness supplies a shim that executes the statements directly.
 * So running the migrations against MySQL proves the DDL is valid MySQL; it does
 * NOT prove dbDelta will parse it.
 *
 * That distinction matters because dbDelta is not a SQL engine. It is a text
 * parser with rules that are neither validated nor forgiving: two spaces after
 * PRIMARY KEY, one definition per line, KEY rather than INDEX. Violate one and
 * dbDelta does not fail — it silently skips part of the definition, and the
 * table is created missing an index nobody notices until a query is slow.
 *
 * Asserting the input contract is the strongest verification available without
 * a WordPress installation, and it covers EVERY migration rather than the one
 * that happened to get a bespoke test.
 *
 * No database is touched: the migrations run against a recorder that captures
 * their SQL instead of executing it.
 */
final class DbDeltaContractIntegrationTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function capturedCreateTableStatements(): array
    {
        require_once __DIR__ . '/../Support/wp-functions.php';

        $recorder                    = new RecordingWpdb();
        $GLOBALS['wpdb']             = $recorder;
        $GLOBALS['awm_test_options'] = [];

        $container = new Container();
        $container->instance(wpdb::class, $recorder);

        (new DatabaseProvider())->register($container);

        /** @var MigrationRegistry $registry */
        $registry = $container->get(MigrationRegistry::class);

        foreach ($registry->all() as $migration) {
            $migration->up();
        }

        unset($GLOBALS['wpdb']);

        return array_values(array_filter(
            $recorder->queries,
            static fn (string $sql): bool => 1 === preg_match('/^\s*CREATE\s+TABLE\s/i', $sql)
        ));
    }

    public function testEveryMigrationProducesAtLeastOneCreateTable(): void
    {
        // Guards the test itself: a capture that silently collected nothing
        // would make every assertion below vacuously true.
        $this->assertGreaterThanOrEqual(10, count($this->capturedCreateTableStatements()));
    }

    public function testPrimaryKeyUsesTheTwoSpacesDbDeltaRequires(): void
    {
        // The single most-cited dbDelta trap. With one space it does not error —
        // it fails to recognise the key and creates the table without it.
        foreach ($this->capturedCreateTableStatements() as $sql) {
            $this->assertMatchesRegularExpression(
                '/PRIMARY KEY {2}\(/',
                $sql,
                'dbDelta needs exactly two spaces after PRIMARY KEY: ' . $this->firstLine($sql)
            );
        }
    }

    public function testKeysAreDeclaredWithKeyNotIndex(): void
    {
        // dbDelta recognises KEY. INDEX is valid MySQL and invisible to it.
        foreach ($this->capturedCreateTableStatements() as $sql) {
            $this->assertDoesNotMatchRegularExpression(
                '/^\s*(UNIQUE\s+)?INDEX\s/mi',
                $sql,
                'Use KEY, not INDEX: ' . $this->firstLine($sql)
            );
        }
    }

    public function testEachDefinitionIsOnItsOwnLine(): void
    {
        // dbDelta splits the body on newlines. Two definitions sharing a line
        // means the second is dropped.
        foreach ($this->capturedCreateTableStatements() as $sql) {
            foreach ($this->bodyLines($sql) as $line) {
                // Commas inside parentheses are a key's column list and are
                // fine; a comma outside them separates definitions, so at most
                // one may appear — the trailing one.
                $outsideParentheses = (string) preg_replace('/\([^)]*\)/', '', $line);

                $this->assertLessThanOrEqual(
                    1,
                    substr_count($outsideParentheses, ','),
                    'A definition line must not contain a second definition: ' . $line
                );
            }
        }
    }

    public function testEveryTableRequestsInnoDbAndACharset(): void
    {
        foreach ($this->capturedCreateTableStatements() as $sql) {
            $this->assertStringContainsString('ENGINE=InnoDB', $sql, $this->firstLine($sql));
            $this->assertStringContainsString('CHARACTER SET', $sql, $this->firstLine($sql));
        }
    }

    public function testTheTableOptionsFollowTheClosingParenthesis(): void
    {
        // Inside the parentheses, ENGINE would be parsed as a column definition.
        foreach ($this->capturedCreateTableStatements() as $sql) {
            $closing = strrpos($sql, ')');
            $engine  = strpos($sql, 'ENGINE=');

            $this->assertIsInt($closing);
            $this->assertIsInt($engine);
            $this->assertGreaterThan($closing, $engine, $this->firstLine($sql));
        }
    }

    public function testColumnTypesAreUppercase(): void
    {
        // dbDelta compares its expected definition against MySQL's reported one
        // after uppercasing the type; mixed case in the source produces spurious
        // "column needs changing" churn on every upgrade.
        foreach ($this->capturedCreateTableStatements() as $sql) {
            foreach ($this->bodyLines($sql) as $line) {
                if (1 !== preg_match('/^(\w+)\s+(\w+)/', $line, $m)) {
                    continue;
                }

                // Key definitions start with KEY / UNIQUE KEY / PRIMARY KEY, so
                // their second word is an index name, not a type.
                if (in_array(strtoupper($m[1]), ['KEY', 'PRIMARY', 'UNIQUE'], true)) {
                    continue;
                }

                $this->assertSame(
                    strtoupper($m[2]),
                    $m[2],
                    'Column types must be uppercase for dbDelta: ' . $line
                );
            }
        }
    }

    /**
     * @return list<string>
     */
    private function bodyLines(string $sql): array
    {
        $open  = strpos($sql, '(');
        $close = strrpos($sql, ')');

        if (false === $open || false === $close) {
            return [];
        }

        $lines = [];

        foreach (explode("\n", substr($sql, $open + 1, $close - $open - 1)) as $line) {
            $line = trim($line);

            if ('' !== $line) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function firstLine(string $sql): string
    {
        return strtok(trim($sql), "\n") ?: $sql;
    }
}
