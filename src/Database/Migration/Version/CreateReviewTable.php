<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;

/**
 * Migration 1.13.0 — the reviews table (a branch's customer ratings).
 *
 * THE RATING IS A SMALL INTEGER, 1..5 — TINYINT UNSIGNED is ample and the Rating
 * value object owns the range. No FLOAT anywhere: the dashboard average is
 * computed with AVG() at read time, never stored, so a stored rating is always a
 * whole star.
 *
 * `booking_id` IS NULLABLE. A walk-in with no booking can still be asked for a
 * rating, so the link to a booking is optional; when present it is a logical
 * relationship, not a declared FOREIGN KEY (consistent with every other table).
 *
 * `comment` IS AN OPTIONAL VARCHAR(1000), matching Review::MAX_COMMENT_LENGTH so
 * the aggregate can never produce a comment the column would silently truncate.
 *
 * ONE SECONDARY INDEX, on `branch_id`: it serves findAll() and the branch
 * average, which are the only branch-scoped reads. `branch_id` is a logical
 * relationship. Timestamps are DATETIME and UTC.
 *
 * FORWARD-ONLY (ADR-004): no down(); a correction is a new migration.
 */
final class CreateReviewTable extends AbstractMigration
{
    /**
     * Held as a constant so the schema can be asserted against the mapper in a
     * test, mirroring CreateCouponTable. dbDelta is whitespace-sensitive and
     * requires two spaces after PRIMARY KEY.
     */
    public const TABLE_BODY = "
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            branch_id BIGINT UNSIGNED NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL,
            booking_id BIGINT UNSIGNED NULL DEFAULT NULL,
            rating TINYINT UNSIGNED NOT NULL DEFAULT 0,
            comment VARCHAR(1000) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY idx_branch (branch_id)
            ";

    public static function version(): string
    {
        return '1.13.0';
    }

    public function description(): string
    {
        return 'Create the reviews table.';
    }

    /**
     * The one index matches the only branch-scoped queries WpdbReviewRepository
     * issues:
     *
     *   PRIMARY (id)          find()/get(), unscoped by surrogate key.
     *   idx_branch            findAll() and branchAverageRating(), both filtered
     *     (branch_id)         on the branch alone.
     */
    public function up(): void
    {
        $this->createTable(Tables::reviews(), self::TABLE_BODY);
    }
}
