<?php

declare(strict_types=1);

namespace AutoWash\Manager\Database\Migration;

/**
 * A single, versioned schema change.
 *
 * Migrations are forward-only — there is deliberately no down() method
 * (ADR-004). Reversible migrations in software we do not operate are a
 * dangerous fiction: we cannot test every downgrade path against unknown
 * customer data, and a half-applied rollback loses records permanently.
 * Recovery is via backup, which is honest about what actually protects the
 * operator.
 *
 * Once a migration has shipped to a customer it is effectively immutable.
 * Correcting a mistake means writing a new migration, never editing an old one:
 * installations that already ran it will never run it again.
 */
interface MigrationInterface
{
    /**
     * Semantic version this migration brings the schema to.
     *
     * Compared with version_compare(), so it must be a valid version string.
     */
    public static function version(): string;

    /**
     * Human-readable summary, written to the log when applied.
     */
    public function description(): string;

    /**
     * Applies the change.
     *
     * @throws MigrationFailedException When the change could not be applied.
     */
    public function up(): void;
}
