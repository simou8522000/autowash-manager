<?php

declare(strict_types=1);

namespace AutoWash\Manager\Tests\Unit\Database\Migration;

use AutoWash\Manager\Database\Migration\MigrationInterface;
use AutoWash\Manager\Database\Migration\MigrationRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

// Fixture classes are colocated with the test that uses them. Splitting six
// three-line fixtures across six files would obscure rather than clarify.
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

/**
 * @covers \AutoWash\Manager\Database\Migration\MigrationRegistry
 */
final class MigrationRegistryTest extends TestCase
{
    /**
     * Registration order must not affect execution order. A migration added to
     * the middle of the list by a merge would otherwise run out of sequence — a
     * fault that is close to invisible in testing and destructive in production.
     */
    public function testMigrationsAreSortedByVersionNotRegistrationOrder(): void
    {
        $registry = new MigrationRegistry([
            new MigrationV200(),
            new MigrationV100(),
            new MigrationV150(),
        ]);

        $this->assertSame(['1.0.0', '1.5.0', '2.0.0'], $this->versionsOf($registry));
    }

    /**
     * A plain string comparison would place 1.10.0 before 1.9.0.
     */
    public function testVersionsAreComparedSemanticallyNotAsStrings(): void
    {
        $registry = new MigrationRegistry([
            new MigrationV1_10_0(),
            new MigrationV1_9_0(),
        ]);

        $this->assertSame(['1.9.0', '1.10.0'], $this->versionsOf($registry));
    }

    /**
     * Two migrations claiming one version means whichever sorts second would
     * never run on an install that upgrades past it.
     */
    public function testDuplicateVersionsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/[Dd]uplicate migration version/');

        new MigrationRegistry([
            new MigrationV100(),
            new MigrationV100Duplicate(),
        ]);
    }

    public function testTargetVersionIsTheHighestRegistered(): void
    {
        $registry = new MigrationRegistry([
            new MigrationV100(),
            new MigrationV200(),
            new MigrationV150(),
        ]);

        $this->assertSame('2.0.0', $registry->targetVersion());
    }

    public function testEmptyRegistryReportsZeroVersion(): void
    {
        $this->assertSame('0.0.0', (new MigrationRegistry())->targetVersion());
    }

    public function testMigrationsCanBeAddedAfterConstruction(): void
    {
        $registry = new MigrationRegistry([new MigrationV200()]);
        $registry->add(new MigrationV100());

        $this->assertSame(['1.0.0', '2.0.0'], $this->versionsOf($registry));
    }

    /**
     * @return list<string>
     */
    private function versionsOf(MigrationRegistry $registry): array
    {
        return array_map(
            static fn (MigrationInterface $m): string => $m::version(),
            $registry->all()
        );
    }
}

/**
 * Fixtures.
 *
 * MigrationInterface::version() is static by design, so each fixture must be a
 * distinct class. That is a deliberate trade in the production interface: a
 * static version means the migration set can be inspected without constructing
 * anything, which is what lets tooling reason about it.
 */
abstract class FixtureMigration implements MigrationInterface
{
    public function description(): string
    {
        return 'Fixture migration.';
    }

    public function up(): void
    {
        // Intentionally empty.
    }
}

final class MigrationV100 extends FixtureMigration
{
    public static function version(): string
    {
        return '1.0.0';
    }
}

final class MigrationV100Duplicate extends FixtureMigration
{
    public static function version(): string
    {
        return '1.0.0';
    }
}

final class MigrationV150 extends FixtureMigration
{
    public static function version(): string
    {
        return '1.5.0';
    }
}

final class MigrationV200 extends FixtureMigration
{
    public static function version(): string
    {
        return '2.0.0';
    }
}

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps
final class MigrationV1_9_0 extends FixtureMigration
{
    public static function version(): string
    {
        return '1.9.0';
    }
}

final class MigrationV1_10_0 extends FixtureMigration
{
    public static function version(): string
    {
        return '1.10.0';
    }
}
