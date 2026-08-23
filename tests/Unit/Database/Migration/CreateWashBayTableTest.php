<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Database\Migration;

use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Provider\DatabaseProvider;
use AutoWashManager\Database\Migration\MigrationRegistry;
use AutoWashManager\Database\Migration\Version\CreateStaffTable;
use AutoWashManager\Database\Migration\Version\CreateWashBayTable;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\WashBay\WashBay;
use AutoWashManager\Domain\WashBay\WashBayStatus;
use AutoWashManager\Infrastructure\Persistence\WashBay\WashBayMapper;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The wash bays migration: its place in the version sequence, and the agreement
 * between its schema and the mapper and repository that have to live on it.
 *
 * WHY THE SCHEMA IS ASSERTED AS TEXT RATHER THAN EXECUTED. dbDelta() ships with
 * WordPress and the test harness runs with WordPress unloaded, which is the
 * deliberate enforcement mechanism for the layering rule — so no migration in
 * this project can be executed by the suite, and none is. Real DDL execution is
 * verified against MySQL through LocalWP, outside CI.
 *
 * What that leaves untested is whether MySQL accepts the statement. What it does
 * NOT leave untested is the failure that is far likelier and far quieter: the
 * migration drifting out of step with WashBayMapper and WpdbWashBayRepository, so
 * that a column one writes is not a column the other created. Those agreements
 * are derived from the mapper and the repository here, not copied by hand, so a
 * change on either side breaks this test rather than production.
 *
 * @covers \AutoWashManager\Database\Migration\Version\CreateWashBayTable
 */
final class CreateWashBayTableTest extends TestCase
{
    /**
     * Columns the mapper writes that a LATER migration adds to this table.
     *
     * This test compares the mapper against migration 1.7.0 alone, so a column
     * introduced by 1.8.0 is legitimately absent here. The authoritative
     * agreement between mapper and schema is asserted over the whole migration
     * set in MigrationDerivedSchemaIntegrationTest, which runs every migration
     * against a real database.
     *
     * @var list<string>
     */
    private const ADDED_BY_LATER_MIGRATIONS = ['name_comparable'];

    // ---------------------------------------------------------------------
    // Identity and version sequence
    // ---------------------------------------------------------------------

    public function testTheVersionIsTheNextInTheSequence(): void
    {
        $this->assertSame('1.7.0', CreateWashBayTable::version());
    }

    public function testTheVersionFollowsTheStaffMigration(): void
    {
        // Staff is 1.6.0. A migration numbered at or below an existing one would
        // never run on an install that has already passed that point.
        $this->assertSame(
            1,
            version_compare(CreateWashBayTable::version(), CreateStaffTable::version())
        );
    }

    public function testItDescribesItself(): void
    {
        $migration = new CreateWashBayTable($this->createMock(wpdb::class));

        $this->assertSame('Create the wash bays table.', $migration->description());
    }

    public function testTheTableNameIsRegisteredWithTables(): void
    {
        // The repository resolves its table through Tables and nothing may
        // concatenate a literal, so the constant is the contract between them.
        $this->assertSame('wash_bays', Tables::WASH_BAYS);
    }

    // ---------------------------------------------------------------------
    // Registry integration
    // ---------------------------------------------------------------------

    public function testItRegistersAlongsideEveryOtherMigration(): void
    {
        // Proves no version collision with the seven already shipped — a
        // duplicate means one of the two would never run.
        $registry = $this->registryOfEveryMigration();

        $this->assertCount(16, $registry->all());
    }

    public function testItSortsIntoPlaceAheadOfTheMigrationsItFollows(): void
    {
        // It is no longer the newest — 1.8.0 adds the canonical name column —
        // so what matters is that it still runs after the tables it depends on
        // and before anything that alters it.
        $versions = array_map(
            static fn (object $m): string => $m::version(),
            $this->registryOfEveryMigration()->all()
        );

        $this->assertSame('1.7.0', $versions[7]);
        $this->assertSame('1.15.0', $this->registryOfEveryMigration()->targetVersion());
    }

    public function testTheFullSequenceIsOrdered(): void
    {
        $versions = array_map(
            static fn (object $m): string => $m::version(),
            $this->registryOfEveryMigration()->all()
        );

        $this->assertSame(
            [
                '1.0.0', '1.1.0', '1.2.0', '1.3.0', '1.4.0', '1.5.0', '1.6.0',
                '1.7.0', '1.8.0', '1.9.0', '1.10.0', '1.11.0', '1.12.0', '1.13.0',
                '1.14.0', '1.15.0',
            ],
            $versions
        );
    }

    // ---------------------------------------------------------------------
    // Columns — the agreement with WashBayMapper
    // ---------------------------------------------------------------------

    public function testEveryColumnTheMapperWritesExists(): void
    {
        // Derived from the mapper, not hand-copied: if the mapper ever writes a
        // column this table does not have, this fails instead of production.
        foreach (array_keys((new WashBayMapper())->toRow($this->bay())) as $column) {
            if (in_array($column, self::ADDED_BY_LATER_MIGRATIONS, true)) {
                continue;
            }

            $this->assertContains(
                $column,
                $this->declaredColumns(),
                sprintf('WashBayMapper writes "%s" but the migration does not create it.', $column)
            );
        }
    }

    public function testTheColumnSetIsExactlyWhatTheMapperNeeds(): void
    {
        // The other direction: no speculative column. The mapper's row plus the
        // surrogate key it does not write is the whole table.
        $expected = array_diff(
            array_merge(['id'], array_keys((new WashBayMapper())->toRow($this->bay()))),
            self::ADDED_BY_LATER_MIGRATIONS
        );

        sort($expected);
        $actual = $this->declaredColumns();
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    public function testTheUpdatePathDoesNotTouchAColumnThatDoesNotExist(): void
    {
        $mapper = new WashBayMapper();

        foreach (array_keys($mapper->toUpdateRow($this->bay())) as $column) {
            if (in_array($column, self::ADDED_BY_LATER_MIGRATIONS, true)) {
                continue;
            }

            $this->assertContains($column, $this->declaredColumns());
        }
    }

    public function testTheLabelColumnMatchesTheAggregateCap(): void
    {
        // VARCHAR(100) must equal WashBay::MAX_NAME_LENGTH, or the aggregate can
        // produce a label the column silently truncates.
        $capped = WashBay::create(BranchId::fromInt(1), str_repeat('a', 500));

        $this->assertSame(100, mb_strlen($capped->name()));
        $this->assertMatchesRegularExpression(
            '/\bname VARCHAR\(100\) NOT NULL\b/',
            CreateWashBayTable::TABLE_BODY
        );
    }

    public function testTheStatusColumnFitsEveryEnumCase(): void
    {
        $longest = 0;

        foreach (WashBayStatus::cases() as $case) {
            $longest = max($longest, strlen($case->value));
        }

        $this->assertMatchesRegularExpression('/\bstatus VARCHAR\((\d+)\)/', CreateWashBayTable::TABLE_BODY);
        $this->assertGreaterThanOrEqual($longest, $this->varcharLength('status'));
    }

    public function testTimestampsAreDatetimeNotTimestamp(): void
    {
        // TIMESTAMP is silently converted against the session timezone, which
        // corrupts UTC values on a server that is not UTC.
        $this->assertMatchesRegularExpression('/\bcreated_at DATETIME\b/', CreateWashBayTable::TABLE_BODY);
        $this->assertMatchesRegularExpression('/\bupdated_at DATETIME\b/', CreateWashBayTable::TABLE_BODY);
        $this->assertStringNotContainsString('TIMESTAMP', CreateWashBayTable::TABLE_BODY);
    }

    public function testTheIdentifierIsAnUnsignedAutoIncrementBigint(): void
    {
        $this->assertMatchesRegularExpression(
            '/\bid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT\b/',
            CreateWashBayTable::TABLE_BODY
        );
    }

    public function testTheBranchReferenceMatchesTheBranchKeyType(): void
    {
        $this->assertMatchesRegularExpression(
            '/\bbranch_id BIGINT UNSIGNED NOT NULL\b/',
            CreateWashBayTable::TABLE_BODY
        );
    }

    public function testNoSchedulingColumnIsPresent(): void
    {
        // The approved architecture keeps all of these outside this module. A
        // column added here would be the first step to a second source of truth
        // about the schedule.
        foreach (
            [
                'occupancy', 'current_booking_id', 'booking_id', 'maintenance',
                'maintenance_until', 'available_from', 'available_until', 'capacity',
                'capacity_usage', 'assigned_staff_id', 'is_occupied',
            ] as $column
        ) {
            $this->assertNotContains(
                $column,
                $this->declaredColumns(),
                sprintf('"%s" belongs to a later module, not the wash bays table.', $column)
            );
        }
    }

    // ---------------------------------------------------------------------
    // Indexes — the agreement with WpdbWashBayRepository
    // ---------------------------------------------------------------------

    public function testThePrimaryKeyIsDeclaredInTheFormDbDeltaRequires(): void
    {
        // dbDelta is whitespace-sensitive and needs two spaces after PRIMARY KEY;
        // with one it silently fails to create the key.
        $this->assertStringContainsString('PRIMARY KEY  (id)', CreateWashBayTable::TABLE_BODY);
    }

    public function testTheCapacityListingIndexExists(): void
    {
        // Serves findActive() and countActive(), and findAll()/countAll() through
        // its leftmost column.
        $this->assertStringContainsString(
            'KEY idx_branch_status_order (branch_id, status, display_order)',
            CreateWashBayTable::TABLE_BODY
        );
    }

    public function testTheLabelLookupIndexExists(): void
    {
        // Serves activeNameExists(), which runs on every create, rename and
        // reactivation — a write path.
        $this->assertStringContainsString(
            'KEY idx_branch_name (branch_id, name)',
            CreateWashBayTable::TABLE_BODY
        );
    }

    public function testThereAreExactlyTwoSecondaryIndexes(): void
    {
        // No speculative index: each one costs write amplification on a table of
        // a handful of rows.
        $this->assertSame(2, substr_count(CreateWashBayTable::TABLE_BODY, 'KEY idx_'));
    }

    public function testThereIsNoUniqueConstraintAnywhere(): void
    {
        // Active-label uniqueness is a conditional rule the application layer
        // owns. A UNIQUE on (branch_id, name) would block the legitimate
        // decommission-and-rebuild cycle; adding status to it would reject two
        // inactive bays sharing a recycled label.
        $this->assertStringNotContainsString('UNIQUE', CreateWashBayTable::TABLE_BODY);
    }

    public function testDisplayOrderIsNotConstrainedToBeUnique(): void
    {
        // Ties are ordinary while an operator rearranges a list; the repository
        // provides deterministic ordering instead.
        $this->assertStringNotContainsString('UNIQUE (branch_id, display_order)', CreateWashBayTable::TABLE_BODY);
    }

    public function testNoForeignKeyIsDeclared(): void
    {
        // Consistent with every other table here: hosts vary in engine and
        // collation, and a declared constraint can fail a routine upgrade.
        $this->assertStringNotContainsString('FOREIGN KEY', CreateWashBayTable::TABLE_BODY);
        $this->assertStringNotContainsString('REFERENCES', CreateWashBayTable::TABLE_BODY);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function bay(): WashBay
    {
        return WashBay::create(BranchId::fromInt(1), 'Bay 1');
    }

    private function registryOfEveryMigration(): MigrationRegistry
    {
        // Sourced from DatabaseProvider rather than listed here. A second copy
        // of the migration set is a second thing to forget: this test existed to
        // catch a missing registration and would have stopped doing so the first
        // time the two lists diverged.
        $container = new Container();
        $container->instance(wpdb::class, $this->createMock(wpdb::class));

        (new DatabaseProvider())->register($container);

        /** @var MigrationRegistry $registry */
        $registry = $container->get(MigrationRegistry::class);

        return $registry;
    }

    /**
     * Column names declared by the migration body, in declaration order.
     *
     * @return list<string>
     */
    private function declaredColumns(): array
    {
        $columns = [];

        foreach (explode("\n", CreateWashBayTable::TABLE_BODY) as $line) {
            $line = trim($line);

            if ('' === $line || str_starts_with($line, 'PRIMARY KEY') || str_starts_with($line, 'KEY ')) {
                continue;
            }

            if (1 === preg_match('/^([a-z_]+)\s+[A-Z]/', $line, $matches)) {
                $columns[] = $matches[1];
            }
        }

        return $columns;
    }

    private function varcharLength(string $column): int
    {
        $pattern = sprintf('/\b%s VARCHAR\((\d+)\)/', preg_quote($column, '/'));

        if (1 === preg_match($pattern, CreateWashBayTable::TABLE_BODY, $matches)) {
            return (int) $matches[1];
        }

        self::fail(sprintf('No VARCHAR length declared for "%s".', $column));
    }
}
