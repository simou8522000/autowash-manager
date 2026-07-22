<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Lifecycle;

/**
 * Contract for bringing the database schema up to date.
 *
 * This interface exists to close a specific architectural hole. Lifecycle
 * components must trigger migrations, but Core may not depend on outer layers
 * (ADR-014). Before this contract existed, Activator and Upgrader imported
 * Database\Migration\Migrator directly — a Core to Database dependency that the
 * layer checker permitted only because Core carried no rules at all.
 *
 * The fix is ordinary Dependency Inversion: Core declares what it needs, the
 * Database layer supplies it, and the container connects them. Core now imports
 * nothing outside Core, and the rule is enforceable rather than merely stated.
 *
 * Kept deliberately narrow. Lifecycle needs to know whether work is pending, to
 * run it, and to report the current version. It has no business seeing the
 * migration list, the registry or the lock.
 *
 * @see \AutoWash\Manager\Database\Migration\Migrator
 */
interface SchemaUpdaterInterface
{
    /**
     * Whether the stored schema version is behind the code.
     */
    public function hasPending(): bool;

    /**
     * Applies any pending schema changes.
     *
     * Implementations must not throw: a schema failure is reported through the
     * return value and the log, never by fatalling the request.
     *
     * @return bool True when the schema is up to date afterwards.
     */
    public function migrate(): bool;

    /**
     * The schema version currently recorded for this installation.
     */
    public function currentVersion(): string;

    /**
     * The last recorded migration failure, or null when the schema is healthy.
     *
     * Exposed here so that admin notices can report a failure without importing
     * from the Database layer.
     */
    public function lastFailure(): ?SchemaFailure;
}
