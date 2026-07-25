<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Migration\Version;

use AutoWashManager\Database\Migration\AbstractMigration;
use AutoWashManager\Database\Schema\Tables;
use AutoWashManager\Domain\Shared\ComparableName;

/**
 * Migration 1.8.0 — the canonical name column for services and wash bays.
 *
 * WHAT THIS FIXES. "No two ACTIVE services at a branch share a name", and the
 * identical rule for wash bay labels, were decided by comparing the display name
 * directly: `WHERE name = ?`. That made the storage engine's collation the
 * arbiter of what "the same name" means. Under a `_ci` collation MySQL treats
 * "Bay 1" and "bay 1" as equal; SQLite compares bytes and does not — so the test
 * suite asserted semantics the product does not ship, and two installs could
 * disagree depending on the site's charset configuration.
 *
 * The rule now lives in the Domain (Shared\ComparableName) and this column
 * stores what it produces. The comparison becomes an equality test between two
 * values the application computed, rather than a question put to the collation.
 *
 * WHY THE COLUMN IS BINARY. Canonicalising is only half the fix. If the column
 * kept the table's `_ci` collation, MySQL would still equate "café" and "cafe"
 * while SQLite would not, and the divergence would survive in a narrower form.
 * `utf8mb4_bin` makes the stored comparison byte-exact, which is precisely
 * SQLite's default for TEXT — so the same two names compare the same way on both
 * engines, which is the entire point.
 *
 * WHY THE OLD INDEX STAYS. `idx_branch_name` still serves lookups and ordering
 * by display name. The new index is what keeps the duplicate check off a table
 * scan on a write path, which is the reason the original migrations documented
 * for having an index on the name at all.
 *
 * THE BACKFILL RUNS IN PHP, NOT SQL. `LOWER()` is not the same function on every
 * engine — SQLite's is ASCII-only, so it would leave Arabic and accented names
 * untouched while MySQL folded them, seeding the column with two different
 * meanings. Reusing ComparableName guarantees existing rows get exactly the
 * value new writes will produce.
 *
 * FORWARD-ONLY, and additive: no existing column or index is altered, so the
 * previous version keeps working against this schema (ADR-004).
 *
 * VEHICLES ARE NOT INCLUDED. `plate_comparable` already stores a domain-computed
 * canonical form, so plates were never at the mercy of case; only their accent
 * handling still follows the column collation. Changing an existing column's
 * collation is a different operation with a different risk profile, and it is
 * recorded as follow-up rather than folded in here.
 */
final class AddComparableNameColumns extends AbstractMigration
{
    private const COLUMN = 'name_comparable';
    private const INDEX = 'idx_branch_name_comparable';

    public static function version(): string
    {
        return '1.8.0';
    }

    public function description(): string
    {
        return 'Add the canonical name column used by the duplicate-name rule.';
    }

    public function up(): void
    {
        // Widths mirror the display columns they are derived from: Service caps
        // names at 150 characters and WashBay at 100, and case folding cannot
        // lengthen a string in characters.
        $this->addComparableName(Tables::services(), 150);
        $this->addComparableName(Tables::washBays(), 100);
    }

    private function addComparableName(string $table, int $length): void
    {
        $this->addColumn(
            $table,
            self::COLUMN,
            sprintf("VARCHAR(%d) NOT NULL DEFAULT '' COLLATE utf8mb4_bin", $length)
        );

        $this->backfill($table);

        $this->addIndex($table, self::INDEX, ['branch_id', self::COLUMN]);
    }

    /**
     * Fills the new column for rows that already exist.
     *
     * A fresh install has none and this does nothing. An upgrade has every row
     * to populate, and until it is populated the duplicate check would match
     * nothing — so this runs before the index is added and before the column is
     * ever queried.
     */
    private function backfill(string $table): void
    {
        $wpdb = $this->wpdb;

        $sql = sprintf('SELECT `id`, `name` FROM `%s`', $table);

        /** @var list<array<string, mixed>> $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is an identifier, which cannot be bound; it comes from Tables, never from input.
        $rows = $wpdb->get_results($sql, ARRAY_A);

        foreach ($rows as $row) {
            $wpdb->update(
                $table,
                [self::COLUMN => ComparableName::from((string) ($row['name'] ?? ''))->value()],
                ['id' => (int) ($row['id'] ?? 0)],
                ['%s'],
                ['%d']
            );
        }
    }
}
