<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\TestSupport;

use AutoWashManager\Tests\Integration\Support\SqliteSchemaTranslator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The translation layer that lets the project's own migrations be the schema
 * every integration test runs against.
 *
 * WHY TEST-SUPPORT CODE IS TESTED. This class is now load-bearing for twelve
 * integration test classes: if it mistranslates a column, every one of them
 * exercises a schema the product does not ship, and they all still pass. That is
 * exactly the failure the handwritten mirrors used to allow, so replacing them
 * with something unverified would have moved the problem rather than solved it.
 *
 * It is a pure string transformation with no database and no WordPress, so it
 * belongs in the Unit suite.
 *
 * @covers \AutoWashManager\Tests\Integration\Support\SqliteSchemaTranslator
 */
final class SqliteSchemaTranslatorTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Auto-increment — the construct SQLite is strictest about
    // ---------------------------------------------------------------------

    public function testAnAutoIncrementColumnBecomesSqlitesExactRequiredForm(): void
    {
        // SQLite honours AUTOINCREMENT only as INTEGER PRIMARY KEY AUTOINCREMENT.
        // BIGINT will not do, and the key may not be declared separately.
        $sql = $this->translateTable('id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,' . "\n" . 'PRIMARY KEY  (id)');

        $this->assertStringContainsString('`id` INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
    }

    public function testTheSeparatePrimaryKeyClauseIsDroppedForAnAutoIncrementColumn(): void
    {
        // Declaring it twice is a syntax error in SQLite.
        $sql = $this->translateTable('id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,' . "\n" . 'PRIMARY KEY  (id)');

        $this->assertSame(1, substr_count($sql, 'PRIMARY KEY'));
    }

    public function testAPrimaryKeyWithoutAutoIncrementIsKept(): void
    {
        $sql = $this->translateTable('code CHAR(3) NOT NULL,' . "\n" . 'PRIMARY KEY  (code)');

        $this->assertStringContainsString('PRIMARY KEY (code)', $sql);
    }

    public function testAnAutoIncrementColumnKeyedOnAnotherColumnIsRefused(): void
    {
        // Not expressible in SQLite, and no migration here needs it — so it must
        // fail rather than be silently reshaped.
        $this->expectException(RuntimeException::class);

        $this->translateTable(
            'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,' . "\n"
            . 'code CHAR(3) NOT NULL,' . "\n"
            . 'PRIMARY KEY  (code)'
        );
    }

    // ---------------------------------------------------------------------
    // Types
    // ---------------------------------------------------------------------

    /**
     * @dataProvider integerTypes
     */
    public function testIntegerFamilyTypesBecomeInteger(string $declared): void
    {
        $sql = $this->translateTable(sprintf('value %s NOT NULL DEFAULT 0', $declared));

        $this->assertStringContainsString('`value` INTEGER NOT NULL DEFAULT 0', $sql);
    }

    /**
     * @return list<array{string}>
     */
    public static function integerTypes(): array
    {
        return [
            ['BIGINT'],
            ['BIGINT UNSIGNED'],
            ['INT UNSIGNED'],
            ['SMALLINT UNSIGNED'],
            ['TINYINT UNSIGNED'],
            ['TINYINT(1)'],
        ];
    }

    /**
     * @dataProvider textTypes
     */
    public function testTextFamilyTypesBecomeText(string $declared): void
    {
        $sql = $this->translateTable(sprintf('value %s NULL', $declared));

        $this->assertStringContainsString('`value` TEXT NULL', $sql);
    }

    /**
     * @return list<array{string}>
     */
    public static function textTypes(): array
    {
        return [['VARCHAR(150)'], ['CHAR(3)'], ['TEXT'], ['LONGTEXT'], ['DATETIME']];
    }

    public function testAnUnmodelledTypeIsRefusedByName(): void
    {
        // The refusal is the design: a migration introducing DECIMAL must be a
        // deliberate decision, not an approximation nobody noticed.
        try {
            $this->translateTable('amount DECIMAL(10,2) NOT NULL DEFAULT 0');

            self::fail('An unmodelled type must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('amount', $e->getMessage());
            $this->assertStringContainsString('DECIMAL', $e->getMessage());
        }
    }

    public function testModifiersAreCarriedThrough(): void
    {
        $sql = $this->translateTable("name VARCHAR(150) NOT NULL DEFAULT ''");

        $this->assertStringContainsString("`name` TEXT NOT NULL DEFAULT ''", $sql);
    }

    public function testANullableColumnKeepsItsNullDefault(): void
    {
        $sql = $this->translateTable('phone VARCHAR(20) NULL DEFAULT NULL');

        $this->assertStringContainsString('`phone` TEXT NULL DEFAULT NULL', $sql);
    }

    public function testAZeroDateDefaultSurvives(): void
    {
        $sql = $this->translateTable("created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00'");

        $this->assertStringContainsString("DEFAULT '0000-00-00 00:00:00'", $sql);
    }

    // ---------------------------------------------------------------------
    // Indexes
    // ---------------------------------------------------------------------

    public function testAnInlineKeyBecomesASeparateCreateIndex(): void
    {
        $statements = $this->translate('KEY idx_branch_status (branch_id, status)');

        $this->assertCount(2, $statements);
        $this->assertStringContainsString('CREATE INDEX', $statements[1]);
        $this->assertStringContainsString('(branch_id, status)', $statements[1]);
    }

    public function testAUniqueKeyBecomesAUniqueIndex(): void
    {
        $statements = $this->translate('UNIQUE KEY idx_slug (slug)');

        $this->assertStringContainsString('CREATE UNIQUE INDEX', $statements[1]);
    }

    public function testIndexNamesArePrefixedWithTheTable(): void
    {
        // The difference that would otherwise bite hardest: MySQL scopes index
        // names per table, SQLite scopes them per database. idx_branch_name
        // legitimately exists on two tables in this project, and without the
        // prefix the second migration fails with "index already exists".
        $first  = $this->translate('KEY idx_branch_name (branch_id, name)', 'wp_customers');
        $second = $this->translate('KEY idx_branch_name (branch_id, name)', 'wp_services');

        $this->assertStringContainsString('wp_customers_idx_branch_name', $first[1]);
        $this->assertStringContainsString('wp_services_idx_branch_name', $second[1]);
        $this->assertNotSame($first[1], $second[1]);
    }

    public function testEveryIndexIsEmitted(): void
    {
        $statements = $this->translate(
            'KEY idx_a (branch_id),' . "\n"
            . 'KEY idx_b (status),' . "\n"
            . 'UNIQUE KEY idx_c (slug)'
        );

        $this->assertCount(4, $statements, 'One table statement plus one per index.');
    }

    // ---------------------------------------------------------------------
    // Table options
    // ---------------------------------------------------------------------

    public function testTheEngineAndCharsetClausesAreDropped(): void
    {
        $sql = (new SqliteSchemaTranslator())->translate(
            "CREATE TABLE `wp_things` (\nid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\nPRIMARY KEY  (id)\n) "
            . 'ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'
        )[0];

        $this->assertStringNotContainsString('ENGINE', $sql);
        $this->assertStringNotContainsString('utf8mb4', $sql);
    }

    public function testTheTableNameSurvivesTheOptionsClause(): void
    {
        // The body contains parentheses and so do the type widths; the closing
        // parenthesis has to be found from the right.
        $sql = (new SqliteSchemaTranslator())->translate(
            "CREATE TABLE wp_things (\nname VARCHAR(150) NOT NULL DEFAULT ''\n) ENGINE=InnoDB"
        )[0];

        $this->assertStringContainsString('CREATE TABLE `wp_things`', $sql);
    }

    // ---------------------------------------------------------------------
    // Recognition and refusal
    // ---------------------------------------------------------------------

    public function testCreateTableStatementsAreRecognised(): void
    {
        $this->assertTrue(SqliteSchemaTranslator::isCreateTable('CREATE TABLE x (id BIGINT)'));
        $this->assertTrue(SqliteSchemaTranslator::isCreateTable("\n  create table x (id BIGINT)"));
    }

    public function testOtherStatementsAreLeftAlone(): void
    {
        $this->assertFalse(SqliteSchemaTranslator::isCreateTable('SELECT * FROM x'));
        $this->assertFalse(SqliteSchemaTranslator::isCreateTable('CREATE INDEX i ON x (a)'));
        $this->assertFalse(SqliteSchemaTranslator::isCreateTable('INSERT INTO x VALUES (1)'));
    }

    public function testAnUnparseableDefinitionIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        $this->translateTable('CONSTRAINT fk_thing FOREIGN KEY (branch_id) REFERENCES branches (id)');
    }

    public function testATableWithNoColumnsIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        $this->translateTable('PRIMARY KEY  (id)');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @return list<string>
     */
    private function translate(string $body, string $table = 'wp_things'): array
    {
        return (new SqliteSchemaTranslator())->translate(
            sprintf(
                "CREATE TABLE `%s` (\nid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n%s\n) ENGINE=InnoDB",
                $table,
                $body
            )
        );
    }

    private function translateTable(string $body): string
    {
        return (new SqliteSchemaTranslator())->translate(
            sprintf("CREATE TABLE `wp_things` (\n%s\n) ENGINE=InnoDB", $body)
        )[0];
    }
}
