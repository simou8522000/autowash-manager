<?php

declare(strict_types=1);

namespace AutoWash\Manager\Database\Migration;

use AutoWash\Manager\Core\Lifecycle\SchemaFailure;
use AutoWash\Manager\Core\Lifecycle\SchemaUpdaterInterface;
use AutoWash\Manager\Core\Logging\LoggerInterface;
use Throwable;

/**
 * Applies pending schema migrations in version order.
 *
 * Three properties make this safe on hosts we do not control:
 *
 * 1. LOCKING. A managed host may serve several concurrent requests during an
 *    upgrade. Without a lock, two workers can run the same CREATE TABLE
 *    simultaneously. An option-based lock serialises them.
 *
 * 2. INCREMENTAL VERSION RECORDING. The stored version advances after each
 *    individual migration, not once at the end. If migration three of five
 *    fails, the install is left at a known version and resumes from four on the
 *    next attempt, rather than in an ambiguous state where it is unclear what
 *    has been applied.
 *
 * 3. NO EXCEPTION ESCAPES TO THE REQUEST. A migration failure is logged at
 *    critical level and recorded for the admin notice, but never fatals the
 *    site. An operator locked out of wp-admin cannot fix anything.
 *
 * Migrations deliberately do not run inside a transaction: MySQL performs an
 * implicit commit on DDL statements, so a wrapping transaction would provide
 * false assurance rather than real atomicity.
 */
final class Migrator implements SchemaUpdaterInterface
{
    public const VERSION_OPTION = 'autowash_db_version';
    public const FAILURE_OPTION = 'autowash_migration_failure';

    /**
     * Deliberately an option rather than a transient. See acquireLock().
     */
    private const LOCK_OPTION = 'autowash_migration_lock';
    private const LOCK_TTL    = 300;

    /**
     * @param MigrationRegistry $registry Ordered migration set.
     */
    public function __construct(
        private readonly MigrationRegistry $registry,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Whether the stored schema version is behind the code.
     */
    public function hasPending(): bool
    {
        return $this->pending() !== [];
    }

    /**
     * Migrations not yet applied, in ascending version order.
     *
     * @return list<MigrationInterface>
     */
    public function pending(): array
    {
        $current = $this->currentVersion();

        return array_values(
            array_filter(
                $this->registry->all(),
                static fn (MigrationInterface $m): bool
                    => version_compare($m::version(), $current, '>')
            )
        );
    }

    public function currentVersion(): string
    {
        $stored = get_option(self::VERSION_OPTION, '0.0.0');

        return is_string($stored) && '' !== $stored ? $stored : '0.0.0';
    }

    public function lastFailure(): ?SchemaFailure
    {
        return SchemaFailure::fromStored(get_option(self::FAILURE_OPTION));
    }

    /**
     * Applies every pending migration.
     *
     * @return bool True when the schema is up to date afterwards.
     */
    public function migrate(): bool
    {
        $pending = $this->pending();

        if ($pending === []) {
            return true;
        }

        if (!$this->acquireLock()) {
            $this->logger->warning(
                'Migration skipped: another process holds the lock.',
                ['current_version' => $this->currentVersion()]
            );

            return false;
        }

        try {
            foreach ($pending as $migration) {
                $this->apply($migration);
            }

            delete_option(self::FAILURE_OPTION);

            return true;
        } catch (MigrationFailedException $e) {
            // Recorded so the admin notice can surface it; deliberately not rethrown.
            update_option(
                self::FAILURE_OPTION,
                [
                    'message' => $e->getMessage(),
                    'version' => $this->currentVersion(),
                    'time'    => time(),
                ],
                false
            );

            $this->logger->critical(
                'Database migration failed. The plugin may not function correctly.',
                [
                    'stopped_at_version' => $this->currentVersion(),
                    'error'              => $e->getMessage(),
                ]
            );

            return false;
        } finally {
            $this->releaseLock();
        }
    }

    private function apply(MigrationInterface $migration): void
    {
        $version = $migration::version();

        try {
            $migration->up();
        } catch (Throwable $e) {
            throw MigrationFailedException::forMigration($version, $e);
        }

        // Advance only after success, so an interrupted run resumes correctly.
        update_option(self::VERSION_OPTION, $version, true);

        $this->logger->info(
            'Migration applied.',
            [
                'version'     => $version,
                'description' => $migration->description(),
            ]
        );
    }

    /**
     * Acquires the migration lock.
     *
     * add_option() is used rather than set_transient() because it is atomic at
     * the database level: the option_name column is unique, so a duplicate key
     * means another process won the race. set_transient() has a read-then-write
     * window that two concurrent workers can both pass through.
     */
    private function acquireLock(): bool
    {
        $acquired = add_option(self::LOCK_OPTION, time(), '', false);

        if ($acquired) {
            return true;
        }

        // Reclaim a stale lock left behind by a process that died mid-migration.
        $heldSince = get_option(self::LOCK_OPTION);

        if (is_numeric($heldSince) && (time() - (int) $heldSince) > self::LOCK_TTL) {
            $this->logger->warning('Reclaiming stale migration lock.');
            update_option(self::LOCK_OPTION, time(), false);

            return true;
        }

        return false;
    }

    private function releaseLock(): void
    {
        delete_option(self::LOCK_OPTION);
    }
}
