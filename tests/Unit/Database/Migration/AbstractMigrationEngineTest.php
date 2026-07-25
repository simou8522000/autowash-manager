<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Database\Migration;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Migration\MigrationFailedException;
use PHPUnit\Framework\TestCase;
use wpdb;

// The fixtures below are colocated with the test that uses them, matching
// MigrationRegistryTest: splitting a two-method double and a three-line
// migration across separate files would obscure rather than clarify.
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the double overrides wpdb's snake_case public API and cannot rename those methods.

/**
 * The storage-engine guarantee behind every transaction in the plugin.
 *
 * WHY THIS TEST EXISTS. TransactionManager's rollback and post-commit event
 * release (ADR-010) are only real on a transactional engine. MyISAM accepts
 * START TRANSACTION and ROLLBACK and silently ignores both, so a rolled-back
 * write stays committed and its domain events are published anyway. The code
 * previously documented an engine assertion that was never implemented — this
 * suite is what stops that from being true again.
 *
 * createTable() itself cannot be executed here: it calls dbDelta(), which ships
 * with WordPress, and the unit suite deliberately runs with WordPress unloaded.
 * The two halves of the guarantee are therefore asserted directly — the engine
 * the statement requests, and the reaction to the engine the server reports.
 *
 * @covers \AutoWashManager\Database\Migration\AbstractMigration
 */
final class AbstractMigrationEngineTest extends TestCase
{
    // ---------------------------------------------------------------------
    // The engine is requested, not left to the server default
    // ---------------------------------------------------------------------

    public function testTheCreateStatementRequestsInnoDbExplicitly(): void
    {
        $sql = $this->migration()->buildSql('wp_awm_things', 'id BIGINT UNSIGNED NOT NULL');

        $this->assertStringContainsString('ENGINE=InnoDB', $sql);
    }

    public function testTheEngineIsDeclaredOnTheTableOptionsNotInsideTheBody(): void
    {
        // Inside the parentheses it would be a column definition and dbDelta
        // would try to diff it as one.
        $sql = $this->migration()->buildSql('wp_awm_things', 'id BIGINT UNSIGNED NOT NULL');

        $closing = strrpos($sql, ')');

        $this->assertIsInt($closing);
        $this->assertGreaterThan($closing, strpos($sql, 'ENGINE=InnoDB'));
    }

    public function testTheCharsetClauseIsStillApplied(): void
    {
        // Requesting the engine must not have displaced the collation, which
        // non-Latin customer and bay names depend on.
        $sql = $this->migration()->buildSql('wp_awm_things', 'id BIGINT UNSIGNED NOT NULL');

        $this->assertStringContainsString('DEFAULT CHARACTER SET utf8mb4', $sql);
    }

    public function testTheBodyIsPassedThroughUntouched(): void
    {
        $body = "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\nPRIMARY KEY  (id)";

        $sql = $this->migration()->buildSql('wp_awm_things', $body);

        $this->assertStringContainsString($body, $sql, 'dbDelta is whitespace-sensitive.');
        $this->assertStringContainsString('CREATE TABLE wp_awm_things', $sql);
    }

    // ---------------------------------------------------------------------
    // The engine the server actually gave us is verified
    // ---------------------------------------------------------------------

    public function testInnoDbIsAccepted(): void
    {
        $migration = $this->migration('InnoDB');

        $migration->assertEngine('wp_awm_things');

        $this->assertTrue(true, 'A transactional engine must not raise.');
    }

    public function testTheEngineComparisonIsCaseInsensitive(): void
    {
        // MySQL reports "InnoDB"; other tooling reports "INNODB". Neither is a
        // reason to refuse an install.
        $this->migration('INNODB')->assertEngine('wp_awm_things');

        $this->assertTrue(true);
    }

    public function testMyIsamIsRejected(): void
    {
        // The whole point: a table that exists and cannot roll back.
        $this->expectException(MigrationFailedException::class);

        $this->migration('MyISAM')->assertEngine('wp_awm_things');
    }

    public function testTheRejectionNamesTheTableAndBothEngines(): void
    {
        // The operator has to be able to act on this without reading the source.
        try {
            $this->migration('MyISAM')->assertEngine('wp_awm_things');

            self::fail('A non-transactional engine must raise.');
        } catch (MigrationFailedException $e) {
            $this->assertStringContainsString('wp_awm_things', $e->getMessage());
            $this->assertStringContainsString('MyISAM', $e->getMessage());
            $this->assertStringContainsString('InnoDB', $e->getMessage());
        }
    }

    public function testAnySubstitutedEngineIsRejected(): void
    {
        // MySQL substitutes the default engine when InnoDB is unavailable unless
        // NO_ENGINE_SUBSTITUTION is set. The check must reject whatever arrives,
        // not just MyISAM.
        foreach (['MEMORY', 'CSV', 'ARCHIVE', 'MRG_MYISAM'] as $engine) {
            try {
                $this->migration($engine)->assertEngine('wp_awm_things');

                self::fail(sprintf('%s is not transactional and must be rejected.', $engine));
            } catch (MigrationFailedException $e) {
                $this->assertStringContainsString($engine, $e->getMessage());
            }
        }
    }

    // ---------------------------------------------------------------------
    // An unanswerable query is not evidence of a fault
    // ---------------------------------------------------------------------

    public function testAnUnreadableEngineDoesNotFailTheMigration(): void
    {
        // A host denying information_schema tells us nothing about the engine.
        // Refusing to install on that evidence would break working sites to
        // punish a permissions setting.
        $this->migration(null)->assertEngine('wp_awm_things');

        $this->assertTrue(true);
    }

    public function testAnEmptyEngineIsTreatedAsUnreadable(): void
    {
        $this->migration('')->assertEngine('wp_awm_things');

        $this->assertTrue(true);
    }

    public function testTheEngineIsReadBackAsReported(): void
    {
        $this->assertSame('InnoDB', $this->migration('InnoDB')->engineOf('wp_awm_things'));
        $this->assertNull($this->migration(null)->engineOf('wp_awm_things'));
    }

    // ---------------------------------------------------------------------
    // The lookup is a prepared statement
    // ---------------------------------------------------------------------

    public function testTheTableNameIsBoundRatherThanInterpolated(): void
    {
        // An interpolated identifier is the shape that hides SQL injection, and
        // it is why this reads information_schema instead of SHOW TABLE STATUS.
        $wpdb      = new EngineReportingWpdb('InnoDB');
        $migration = new EngineTestMigration($wpdb);

        $migration->engineOf('wp_awm_things');

        $this->assertNotSame([], $wpdb->preparedQueries);
        $this->assertStringContainsString('information_schema.TABLES', $wpdb->preparedQueries[0]);
        $this->assertStringContainsString('%s', $wpdb->preparedQueries[0]);
        $this->assertSame(['wp_awm_things'], $wpdb->preparedArgs[0]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function migration(?string $engine = 'InnoDB'): EngineTestMigration
    {
        return new EngineTestMigration(new EngineReportingWpdb($engine));
    }
}

/**
 * A wpdb that reports a canned storage engine and records what it was asked.
 *
 * Signatures mirror FakeWpdb, which is the project's established shape for a
 * wpdb stand-in.
 */
final class EngineReportingWpdb extends wpdb
{
    public string $last_error = '';

    /** @var list<string> */
    public array $preparedQueries = [];

    /** @var list<list<mixed>> */
    public array $preparedArgs = [];

    public function __construct(
        private readonly ?string $engine = 'InnoDB',
    ) {
    }

    public function prepare(string $query, mixed ...$args): string
    {
        $this->preparedQueries[] = $query;
        $this->preparedArgs[]    = array_values($args);

        return $query;
    }

    public function get_var(string $query, int $x = 0, int $y = 0): string|int|null
    {
        return $this->engine;
    }

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
    }
}

/**
 * Exposes the protected schema primitives so they can be driven directly.
 *
 * createTable() is not exercised: it requires dbDelta(), which needs WordPress
 * loaded, and loading WordPress into the unit suite would defeat the layering
 * check that suite exists to enforce.
 */
final class EngineTestMigration extends AbstractMigration
{
    public static function version(): string
    {
        return '0.0.1';
    }

    public function description(): string
    {
        return 'Engine enforcement fixture.';
    }

    public function up(): void
    {
        // Intentionally empty — this fixture drives the primitives directly.
    }

    public function buildSql(string $table, string $body): string
    {
        return $this->createTableSql($table, $body);
    }

    public function assertEngine(string $table): void
    {
        $this->assertTransactionalEngine($table);
    }

    public function engineOf(string $table): ?string
    {
        return $this->tableEngine($table);
    }
}
