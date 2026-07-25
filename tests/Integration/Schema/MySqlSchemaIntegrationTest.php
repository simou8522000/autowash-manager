<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Schema;

use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;

/**
 * The properties that only a real MySQL server can confirm.
 *
 * Everything else in the integration suite runs on both engines and asserts
 * behaviour. This class asserts the things SQLite structurally cannot answer:
 * storage engine, character set, collation, and MySQL's own view of the indexes
 * the migrations declare.
 *
 * IT SKIPS ON SQLITE RATHER THAN BEING A SEPARATE SUITE. A second suite is a
 * second thing to run, and the one nobody runs is the one that rots. Skipped
 * tests are visible in every local run as a reminder that this coverage exists
 * and is not currently being exercised.
 *
 * WHAT THIS FINALLY CLOSES. Nine tables, ten migrations, one ALTER and one
 * backfill had never executed against the engine they are written for. The
 * ENGINE=InnoDB enforcement added in TD-1 could not fire on SQLite, because
 * `information_schema` is unreadable there and the check is deliberately
 * fail-open. Here it runs for real.
 */
final class MySqlSchemaIntegrationTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->requireMySql();
    }

    // ---------------------------------------------------------------------
    // Engine — the guarantee every transaction in the plugin rests on
    // ---------------------------------------------------------------------

    public function testEveryTableIsInnoDb(): void
    {
        // MyISAM accepts START TRANSACTION and silently ignores it, so a
        // rolled-back write would stay committed and its domain events would be
        // published anyway (ADR-010).
        foreach (Tables::all() as $table) {
            $this->assertSame(
                'InnoDB',
                $this->tableAttribute($table, 'ENGINE'),
                sprintf('%s is not transactional; rollback would silently do nothing.', $table)
            );
        }
    }

    public function testTheEngineAssertionActuallyRanRatherThanFailingOpen(): void
    {
        // TD-1's check returns early when information_schema cannot be read. On
        // SQLite that is every time. This proves the column is readable here, so
        // the assertion above is evidence rather than an empty pass.
        $this->assertNotNull($this->tableAttribute(Tables::bookings(), 'ENGINE'));
    }

    // ---------------------------------------------------------------------
    // Charset and collation
    // ---------------------------------------------------------------------

    public function testEveryTableIsUtf8mb4(): void
    {
        // Arabic customer names and emoji both require it; utf8 (3-byte) would
        // truncate or reject them.
        foreach (Tables::all() as $table) {
            $collation = (string) $this->tableAttribute($table, 'TABLE_COLLATION');

            $this->assertStringStartsWith('utf8mb4', $collation, $table . ' is not utf8mb4.');
        }
    }

    public function testTheComparableNameColumnsAreBinary(): void
    {
        // TD-3's core claim: canonicalising in the Domain only makes the two
        // engines agree if the column compares byte-exactly. Under a _ci
        // collation MySQL would still equate "café" and "cafe" while SQLite
        // would not, and the divergence would survive in a narrower form.
        foreach ([Tables::services(), Tables::washBays()] as $table) {
            $this->assertSame(
                'utf8mb4_bin',
                $this->columnCollation($table, 'name_comparable'),
                sprintf('%s.name_comparable must compare byte-exactly.', $table)
            );
        }
    }

    // ---------------------------------------------------------------------
    // Indexes
    // ---------------------------------------------------------------------

    public function testTheHotPathIndexesExist(): void
    {
        $expected = [
            Tables::services() => [
                'PRIMARY',
                'idx_branch_status_order',
                'idx_branch_name',
                'idx_branch_name_comparable',
            ],
            Tables::washBays() => [
                'PRIMARY',
                'idx_branch_status_order',
                'idx_branch_name',
                'idx_branch_name_comparable',
            ],
            Tables::staff()    => ['PRIMARY', 'idx_branch_status_order'],
            Tables::vehicles() => ['PRIMARY', 'idx_branch_plate'],
        ];

        foreach ($expected as $table => $indexes) {
            foreach ($indexes as $index) {
                $this->assertContains(
                    $index,
                    $this->indexNames($table),
                    sprintf('%s is missing index %s.', $table, $index)
                );
            }
        }
    }

    public function testTheUniqueIndexesAreActuallyUnique(): void
    {
        // Declared UNIQUE KEY, and MySQL is the only engine that can confirm it
        // was created as one rather than as an ordinary key.
        $expected = [
            [Tables::customers(), 'idx_branch_phone'],
            [Tables::bookings(), 'idx_branch_reference'],
            [Tables::bookingItems(), 'idx_booking_position'],
            [Tables::branches(), 'idx_slug'],
        ];

        foreach ($expected as [$table, $index]) {
            $this->assertTrue(
                $this->indexIsUnique($table, $index),
                sprintf('%s.%s must be UNIQUE.', $table, $index)
            );
        }
    }

    public function testTheNameColumnsAreNotUnique(): void
    {
        // The deliberate absence. "No two ACTIVE services share a name" cannot
        // be a database UNIQUE, because a retired service must keep its name
        // while a new one takes it. A UNIQUE here would block that permanently.
        $this->assertFalse($this->indexIsUnique(Tables::services(), 'idx_branch_name'));
        $this->assertFalse($this->indexIsUnique(Tables::washBays(), 'idx_branch_name_comparable'));
    }

    // ---------------------------------------------------------------------
    // ALTER and idempotence — migration 1.8.0 is the first non-CREATE migration
    // ---------------------------------------------------------------------

    public function testTheAlterMigrationAddedItsColumn(): void
    {
        foreach ([Tables::services(), Tables::washBays()] as $table) {
            $this->assertContains('name_comparable', $this->columnNames($table));
        }
    }

    public function testTheComparableColumnWidthMatchesItsDisplayColumn(): void
    {
        // Case folding cannot lengthen a string in characters, so the canonical
        // column must be at least as wide as the name it is derived from — or a
        // long name would be silently truncated on the way in under strict mode.
        $this->assertSame(150, $this->columnLength(Tables::services(), 'name_comparable'));
        $this->assertSame(100, $this->columnLength(Tables::washBays(), 'name_comparable'));
    }

    public function testRunningEveryMigrationAgainChangesNothing(): void
    {
        // Idempotence, on the engine where it matters. A migration interrupted
        // by a host timeout is re-run on the next request; addColumn() and
        // addIndex() guard on information_schema, which is readable here — the
        // condition under which those guards were written.
        $before = $this->schemaFingerprint();

        foreach (self::migrations($this->wpdb) as $migration) {
            $migration->up();
        }

        $this->assertSame($before, $this->schemaFingerprint(), 'Re-running migrations altered the schema.');
    }

    public function testMigrationsRunInRegistryOrder(): void
    {
        // The ALTER in 1.8.0 targets tables created by 1.5.0 and 1.7.0. If the
        // registry ever stopped sorting by version, that ALTER would run against
        // a table that does not exist yet.
        $versions = array_map(
            static fn (object $m): string => $m::version(),
            self::migrations($this->wpdb)
        );

        $sorted = $versions;
        usort($sorted, 'version_compare');

        $this->assertSame($sorted, $versions);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function tableAttribute(string $table, string $column): ?string
    {
        $value = $this->wpdb->get_var(
            $this->wpdb->prepare(
                sprintf(
                    'SELECT %s FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %%s LIMIT 1',
                    $column
                ),
                $table
            )
        );

        return is_string($value) ? $value : null;
    }

    private function columnCollation(string $table, string $column): ?string
    {
        $value = $this->wpdb->get_var(
            $this->wpdb->prepare(
                'SELECT COLLATION_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
                $table,
                $column
            )
        );

        return is_string($value) ? $value : null;
    }

    private function columnLength(string $table, string $column): ?int
    {
        $value = $this->wpdb->get_var(
            $this->wpdb->prepare(
                'SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
                $table,
                $column
            )
        );

        return null === $value ? null : (int) $value;
    }

    private function indexIsUnique(string $table, string $index): bool
    {
        $nonUnique = $this->wpdb->get_var(
            $this->wpdb->prepare(
                'SELECT NON_UNIQUE FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s LIMIT 1',
                $table,
                $index
            )
        );

        return '0' === (string) $nonUnique;
    }

    /**
     * Column and index shape of every plugin table, for comparison before and
     * after a repeated migration run.
     *
     * @return array<string, array{columns: list<string>, indexes: list<string>}>
     */
    private function schemaFingerprint(): array
    {
        $fingerprint = [];

        foreach (Tables::all() as $table) {
            $indexes = $this->indexNames($table);
            sort($indexes);

            $fingerprint[$table] = [
                'columns' => $this->columnNames($table),
                'indexes' => $indexes,
            ];
        }

        return $fingerprint;
    }
}
