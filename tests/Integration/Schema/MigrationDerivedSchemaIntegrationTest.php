<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Schema;

use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;

/**
 * Proves the integration suite's schema comes from the migrations and nowhere
 * else.
 *
 * The suite previously carried a handwritten SQLite mirror of every table. The
 * risk was not that the mirrors were wrong on the day they were written — it was
 * that nothing would notice when they stopped matching. These assertions are
 * what replaces that hope: they fail if the migrations stop being the source, if
 * a registered migration stops being applied, or if a table the product ships is
 * missing from the harness.
 */
final class MigrationDerivedSchemaIntegrationTest extends IntegrationTestCase
{
    public function testEveryTableThePluginOwnsExists(): void
    {
        // Tables::all() is the plugin's own inventory — the list the uninstaller
        // drops. Deriving the expectation from it means a new table is covered
        // here the moment it is registered for production.
        //
        // The carve-out that used to sit here, excluding `settings` because no
        // migration created it, is gone: the orphan constant was removed. The
        // full two-way equality now lives in TableRegistryIntegrationTest.
        foreach (Tables::all() as $table) {
            $this->assertTrue(
                $this->tableExistsInDatabase($table),
                sprintf('Migrations did not create "%s", which the plugin claims to own.', $table)
            );
        }
    }

    public function testTheSchemaIsBuiltWithoutAnyHandwrittenMirror(): void
    {
        // Structural: the base class no longer offers per-module schema helpers,
        // so a test cannot reintroduce a second definition by calling one.
        foreach (
            [
                'createBranchesTable', 'createCustomersTable', 'createVehiclesTable',
                'createBookingTables', 'createServicesTable', 'createStaffTable',
                'createWashBaysTable',
            ] as $method
        ) {
            $this->assertFalse(
                method_exists(IntegrationTestCase::class, $method),
                sprintf('%s() is a second schema definition; the migration is the only one.', $method)
            );
        }
    }

    public function testColumnsComeFromTheMigrationNotAMirror(): void
    {
        // A column added to a migration reaches the tests automatically. This
        // asserts a few that only ever existed in the migration DDL.
        $columns = $this->columnNames(Tables::washBays());

        // `name_comparable` is last because migration 1.8.0 added it to an
        // existing table — which is itself the point: a later migration's column
        // reaches the tests without anyone updating a mirror.
        $this->assertSame(
            [
                'id', 'branch_id', 'name', 'status', 'display_order',
                'created_at', 'updated_at', 'name_comparable',
            ],
            $columns
        );
    }

    public function testTheAutoIncrementKeySurvivedTranslation(): void
    {
        // The construct SQLite is strictest about, and the one most likely to be
        // silently lost: without it, inserts do not generate identifiers and
        // every repository save would misbehave.
        $this->wpdb->insert(
            Tables::washBays(),
            ['branch_id' => 1, 'name' => 'Bay 1', 'status' => 'active'],
            ['%d', '%s', '%s']
        );

        $this->assertGreaterThan(0, $this->wpdb->insert_id);
    }

    public function testIndexNamesFromDifferentTablesCoexist(): void
    {
        // idx_branch_name is declared by both the customers and services
        // migrations. MySQL scopes index names per table and SQLite per
        // database, so both migrations applying cleanly is the proof — on MySQL
        // that the names are legal as written, on SQLite that the translator's
        // prefixing avoided the collision.
        $matching = array_filter(
            array_merge(
                $this->indexNames(Tables::customers()),
                $this->indexNames(Tables::services())
            ),
            static fn (string $name): bool => str_contains($name, 'idx_branch_name')
        );

        $this->assertGreaterThanOrEqual(2, count($matching));
    }

    public function testUniqueConstraintsFromMigrationsAreEnforced(): void
    {
        // The customers migration declares UNIQUE KEY idx_branch_phone. If the
        // translator dropped uniqueness, this insert would succeed twice and the
        // customer identity rule would be untested everywhere else.
        $table = Tables::customers();

        $this->wpdb->query(
            sprintf("INSERT INTO `%s` (branch_id, display_name, phone) VALUES (1, 'A', '+966500000001')", $table)
        );

        $second = $this->wpdb->query(
            sprintf("INSERT INTO `%s` (branch_id, display_name, phone) VALUES (1, 'B', '+966500000001')", $table)
        );

        $this->assertFalse($second, 'The UNIQUE key declared by the migration must be enforced.');
    }
}
