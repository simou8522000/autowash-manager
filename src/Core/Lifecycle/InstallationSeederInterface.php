<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Lifecycle;

/**
 * Populates the data an installation cannot function without.
 *
 * Declared in Core because the Activator must trigger seeding, and Core may not
 * depend on outer layers (ADR-014). The implementation lives in the Database
 * layer and is connected by a provider — the same inversion used for
 * SchemaUpdaterInterface.
 *
 * Distinct from a migration on purpose. Migrations change SCHEMA and are
 * forward-only, immutable once shipped, and run exactly once per version.
 * Seeding creates DATA, must be idempotent, and may legitimately need to run
 * again on an installation that already migrated — for instance if a default
 * branch were deleted by hand. Conflating the two would either make seeding
 * unrepeatable or make migrations rerunnable, and both are worse.
 */
interface InstallationSeederInterface
{
    /**
     * Ensures required baseline data exists.
     *
     * MUST be idempotent: activation, deactivation and reactivation is a routine
     * support instruction, and it must not duplicate anything.
     *
     * MUST NOT throw. A seeding failure is logged and reported; it never
     * prevents activation, because a plugin that cannot be activated also cannot
     * be repaired through the admin screens.
     */
    public function seed(): void;
}
