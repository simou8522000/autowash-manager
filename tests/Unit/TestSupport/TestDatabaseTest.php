<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\TestSupport;

use AutoWashManager\Tests\Integration\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Which engine the integration suite connects to.
 *
 * WHY THIS IS TESTED. The selection rule is the one part of the MySQL work that
 * can be verified without a MySQL server, and it is also the part whose failure
 * is silent: a misread variable means the suite falls back to SQLite, passes,
 * and proves nothing about the engine it claimed to test. That is precisely the
 * situation this work exists to end, so the rule itself is pinned.
 *
 * The environment is injected, which is why these assertions are possible at
 * all — reading getenv() directly would have made the rule untestable.
 *
 * @covers \AutoWashManager\Tests\Integration\Support\TestDatabase
 */
final class TestDatabaseTest extends TestCase
{
    public function testSqliteIsTheDefault(): void
    {
        // A developer with no MySQL server must get the same green suite as
        // before. MySQL is what CI adds, not what everyone must install.
        $database = TestDatabase::fromArray([]);

        $this->assertFalse($database->isMySql());
        $this->assertSame('sqlite::memory:', $database->dsn);
    }

    public function testMySqlIsChosenWhenADatabaseNameIsPresent(): void
    {
        $database = TestDatabase::fromArray(['AWM_TEST_DB_NAME' => 'autowash_test']);

        $this->assertTrue($database->isMySql());
    }

    public function testAnEmptyDatabaseNameFallsBackToSqlite(): void
    {
        // An exported-but-empty variable is the shape of a misconfigured CI job.
        // Treating it as "configured" would connect to nothing.
        foreach (['', '   '] as $value) {
            $this->assertFalse(TestDatabase::fromArray(['AWM_TEST_DB_NAME' => $value])->isMySql());
        }
    }

    public function testTheDsnCarriesHostPortDatabaseAndCharset(): void
    {
        $database = TestDatabase::fromArray([
            'AWM_TEST_DB_NAME' => 'autowash_test',
            'AWM_TEST_DB_HOST' => 'db.internal',
            'AWM_TEST_DB_PORT' => '3307',
        ]);

        $this->assertSame(
            'mysql:host=db.internal;port=3307;dbname=autowash_test;charset=utf8mb4',
            $database->dsn
        );
    }

    public function testHostAndPortHaveWorkingDefaults(): void
    {
        // GitHub's service containers publish on 127.0.0.1:3306, so the common
        // case needs only the database name.
        $database = TestDatabase::fromArray(['AWM_TEST_DB_NAME' => 'autowash_test']);

        $this->assertStringContainsString('host=127.0.0.1', $database->dsn);
        $this->assertStringContainsString('port=3306', $database->dsn);
    }

    public function testTheCharsetIsUtf8mb4(): void
    {
        // Connecting as latin1 would corrupt Arabic names on the way in and the
        // corruption would look like a mapper bug.
        $this->assertStringContainsString(
            'charset=utf8mb4',
            TestDatabase::fromArray(['AWM_TEST_DB_NAME' => 'x'])->dsn
        );
    }

    public function testCredentialsArePassedThroughWithAUsableDefaultUser(): void
    {
        $explicit = TestDatabase::fromArray([
            'AWM_TEST_DB_NAME'     => 'x',
            'AWM_TEST_DB_USER'     => 'wash',
            'AWM_TEST_DB_PASSWORD' => 'secret',
        ]);

        $this->assertSame('wash', $explicit->user);
        $this->assertSame('secret', $explicit->password);

        $this->assertSame('root', TestDatabase::fromArray(['AWM_TEST_DB_NAME' => 'x'])->user);
    }

    public function testAnEmptyPasswordIsPreservedRatherThanDefaulted(): void
    {
        // A blank root password is normal on a local MySQL, and substituting
        // anything for it would make the connection fail in a confusing way.
        $database = TestDatabase::fromArray([
            'AWM_TEST_DB_NAME'     => 'x',
            'AWM_TEST_DB_PASSWORD' => '',
        ]);

        $this->assertSame('', $database->password);
    }
}
