<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.14.0 — the coupon link on payments.
 *
 * WHAT THIS ENABLES. A coupon's "revenue" — the money taken on transactions that
 * used the code — had nowhere to come from, because a payment did not record
 * which coupon (if any) was applied. This adds `coupon_id` so a payment can carry
 * that attribution, and `idx_coupon` so the per-coupon revenue sum is not a table
 * scan.
 *
 * NULLABLE, because most payments use no coupon. When present it is a logical
 * relationship, not a declared FOREIGN KEY — consistent with `booking_id` on the
 * same table and every other cross-table reference here.
 *
 * NO BACKFILL. Existing payments predate the attribution and are genuinely
 * unattributed; leaving them NULL is correct, not a gap to fill. A fresh install
 * has no rows at all.
 *
 * FORWARD-ONLY, and additive: no existing column or index is altered, so the
 * previous version keeps working against this schema (ADR-004).
 */
final class AddPaymentCouponColumn extends AbstractMigration
{
    private const COLUMN = 'coupon_id';
    private const INDEX  = 'idx_coupon';

    public static function version(): string
    {
        return '1.14.0';
    }

    public function description(): string
    {
        return 'Add the coupon link to payments for per-coupon revenue.';
    }

    public function up(): void
    {
        $this->addColumn(Tables::payments(), self::COLUMN, 'BIGINT UNSIGNED NULL DEFAULT NULL');
        $this->addIndex(Tables::payments(), self::INDEX, [self::COLUMN]);
    }
}
