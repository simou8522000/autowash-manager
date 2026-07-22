<?php

declare(strict_types=1);

namespace AutoWash\Manager\Database\Migration;

use InvalidArgumentException;

/**
 * Ordered collection of every migration the plugin ships.
 *
 * Sorting is by semantic version rather than registration order, so a migration
 * added to the middle of the list by a merge cannot silently run out of
 * sequence. Duplicate versions are rejected outright: two migrations claiming
 * the same version means one of them would never run on an installation that
 * upgrades past it, which is close to undetectable in testing.
 */
final class MigrationRegistry
{
    /**
     * @var list<MigrationInterface>
     */
    private array $migrations = [];

    private bool $sorted = true;

    /**
     * @param list<MigrationInterface> $migrations
     */
    public function __construct(array $migrations = [])
    {
        foreach ($migrations as $migration) {
            $this->add($migration);
        }
    }

    public function add(MigrationInterface $migration): void
    {
        $version = $migration::version();

        foreach ($this->migrations as $existing) {
            if ($existing::version() === $version) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Duplicate migration version "%s": %s and %s both claim it.',
                        $version,
                        $existing::class,
                        $migration::class
                    )
                );
            }
        }

        $this->migrations[] = $migration;
        $this->sorted       = false;
    }

    /**
     * Every migration, ascending by version.
     *
     * @return list<MigrationInterface>
     */
    public function all(): array
    {
        if (!$this->sorted) {
            usort(
                $this->migrations,
                static fn (MigrationInterface $a, MigrationInterface $b): int
                    => version_compare($a::version(), $b::version())
            );

            $this->sorted = true;
        }

        return $this->migrations;
    }

    /**
     * Version the schema reaches once every migration has run.
     */
    public function targetVersion(): string
    {
        $all = $this->all();

        if ($all === []) {
            return '0.0.0';
        }

        return end($all)::version();
    }
}
