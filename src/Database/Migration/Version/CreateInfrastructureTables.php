<?php

declare(strict_types=1);

namespace AutoWash\Manager\Database\Migration\Version;

use AutoWash\Manager\Database\Migration\AbstractMigration;
use AutoWash\Manager\Database\Schema\Tables;

/**
 * Migration 1.0.0 — creates the tables the foundation itself requires.
 *
 * Scope note: this migration deliberately creates ONLY infrastructure tables.
 * Business tables (branches, customers, vehicles, service items, bookings)
 * belong to Phase 2 and arrive with the entities and repositories that give
 * their columns meaning. Creating them now would mean guessing at a schema
 * before the domain model exists, and a shipped migration cannot be edited
 * afterwards (ADR-004).
 *
 * Both tables carry `branch_id` from the outset, per ADR-008.
 */
final class CreateInfrastructureTables extends AbstractMigration
{
    public static function version(): string
    {
        return '1.0.0';
    }

    public function description(): string
    {
        return 'Create infrastructure tables: application log and domain event log.';
    }

    public function up(): void
    {
        $this->createLogsTable();
        $this->createEventLogTable();
    }

    /**
     * Application log (ARCHITECTURE.md §12).
     *
     * `severity` is stored alongside the textual level so that "everything at
     * warning or worse" is an indexed integer range scan rather than an IN()
     * over strings — the log viewer's most common filter.
     */
    private function createLogsTable(): void
    {
        $this->createTable(
            Tables::logs(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NULL DEFAULT NULL,
            level VARCHAR(20) NOT NULL DEFAULT 'info',
            severity TINYINT UNSIGNED NOT NULL DEFAULT 6,
            message VARCHAR(1000) NOT NULL DEFAULT '',
            context LONGTEXT NULL,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_severity_created (severity, created_at),
            KEY idx_created (created_at),
            KEY idx_branch_created (branch_id, created_at)
            "
        );
    }

    /**
     * Domain event audit trail (ARCHITECTURE.md §11).
     *
     * Separate from the application log because the two answer different
     * questions and have different retention needs. The application log answers
     * "what went wrong?" and is pruned aggressively. The event log answers "what
     * happened to this booking, and when?" — an operational and occasionally
     * legal record that is retained far longer.
     *
     * `entity_type` and `entity_id` are stored generically so that the trail can
     * be filtered to a single booking or customer without this table needing a
     * foreign key to every future domain.
     */
    private function createEventLogTable(): void
    {
        $this->createTable(
            Tables::eventLog(),
            "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NULL DEFAULT NULL,
            event_name VARCHAR(100) NOT NULL DEFAULT '',
            entity_type VARCHAR(50) NULL DEFAULT NULL,
            entity_id BIGINT UNSIGNED NULL DEFAULT NULL,
            user_id BIGINT UNSIGNED NULL DEFAULT NULL,
            payload LONGTEXT NULL,
            occurred_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_event_occurred (event_name, occurred_at),
            KEY idx_entity (entity_type, entity_id),
            KEY idx_branch_occurred (branch_id, occurred_at)
            "
        );
    }
}
