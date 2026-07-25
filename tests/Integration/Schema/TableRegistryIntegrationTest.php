<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Integration\Schema;

use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Tests\Integration\Support\IntegrationTestCase;

/**
 * Tables::all() and the migrations describe the same set of tables.
 *
 * WHY THIS TEST EXISTS. Tables::all() is what the uninstaller drops. Nothing
 * previously checked it against reality, and it was wrong in both directions at
 * once: it listed `settings`, a table no migration has ever created, while three
 * real tables were missing from the uninstaller's own separate copy of the list.
 * A table created but unlisted survives an opted-in deletion; a table listed but
 * never created is a lie about what the plugin owns.
 *
 * The assertion is deliberately a SET EQUALITY rather than two containment
 * checks in one direction. Either half alone would have passed while the other
 * defect stood.
 *
 * This is possible only because the integration harness runs the real migrations
 * (see IntegrationTestCase): the "what exists" side of the comparison is the
 * database itself, not a second description of it.
 */
final class TableRegistryIntegrationTest extends IntegrationTestCase
{
    public function testTheRegistryMatchesWhatTheMigrationsCreateExactly(): void
    {
        $created = $this->pluginTableNames();
        $listed  = Tables::all();

        sort($created);
        sort($listed);

        $this->assertSame(
            $created,
            $listed,
            'Tables::all() and the migrations disagree. A table created but unlisted survives an '
            . 'opted-in uninstall; a table listed but never created is a claim the plugin cannot honour.'
        );
    }

    public function testAMigrationCannotAddATableWithoutRegisteringIt(): void
    {
        // The direction that leaves customer data behind. Stated separately from
        // the equality above so a failure names the actual consequence.
        foreach ($this->pluginTableNames() as $table) {
            $this->assertContains(
                $table,
                Tables::all(),
                sprintf(
                    'Migrations create "%s" but Tables::all() omits it, so an opted-in uninstall '
                    . 'would leave it — and its data — on disk.',
                    $table
                )
            );
        }
    }

    public function testTheRegistryCannotNameATableThatIsNeverCreated(): void
    {
        foreach (Tables::all() as $table) {
            $this->assertContains(
                $table,
                $this->pluginTableNames(),
                sprintf('Tables::all() claims "%s", but no migration creates it.', $table)
            );
        }
    }

    public function testTheDropOrderPutsChildrenBeforeParents(): void
    {
        // Order is part of the contract: a later version declaring foreign keys
        // must be able to rely on it without the uninstaller being revisited.
        $positions = array_flip(Tables::all());

        $this->assertLessThan(
            $positions[Tables::bookings()],
            $positions[Tables::bookingItems()],
            'Booking items reference bookings and must be dropped first.'
        );

        foreach ([Tables::customers(), Tables::vehicles(), Tables::staff(), Tables::washBays()] as $child) {
            $this->assertLessThan(
                $positions[Tables::branches()],
                $positions[$child],
                'Every branch-scoped table must be dropped before branches.'
            );
        }
    }
}
