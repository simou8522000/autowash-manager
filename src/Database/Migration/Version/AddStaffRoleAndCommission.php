<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.15.0 — role and commission on staff.
 *
 * The roster began as the smallest aggregate in the project — a name, a phone
 * and an active flag — deliberately deferring everything else to later modules.
 * The web app's employee screen surfaces two of those deferred fields, so they
 * are added now: a free-text `role` (job title) and a whole-percentage
 * `commission_pct`.
 *
 * `role` IS NULLABLE and free text, not an enum: a branch's role names are its
 * own, and nothing in the roster acts on the value, so a constrained set would
 * be a rule with no enforcer. `commission_pct` is a small unsigned integer with a
 * default of 0 — the aggregate caps it at 100, and there is no fractional
 * commission.
 *
 * NEITHER IS INDEXED: nothing queries staff by role or commission. NO BACKFILL —
 * existing staff genuinely have no recorded role and a zero commission until an
 * operator sets them.
 *
 * FORWARD-ONLY, and additive: no existing column or index is altered, so the
 * previous version keeps working against this schema (ADR-004).
 */
final class AddStaffRoleAndCommission extends AbstractMigration
{
    public static function version(): string
    {
        return '1.15.0';
    }

    public function description(): string
    {
        return 'Add role and commission columns to staff.';
    }

    public function up(): void
    {
        $this->addColumn(Tables::staff(), 'role', 'VARCHAR(60) NULL DEFAULT NULL');
        $this->addColumn(Tables::staff(), 'commission_pct', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0');
    }
}
