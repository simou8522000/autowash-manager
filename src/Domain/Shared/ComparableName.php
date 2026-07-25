<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared;

/**
 * The canonical form of a business name, used to decide whether two names are
 * "the same" for a uniqueness rule.
 *
 * WHY THIS EXISTS. "No two ACTIVE services at a branch share a name" and the
 * identical rule for wash bays were, until now, decided by the database. The
 * application asked `WHERE name = ?` and whatever the column's collation said
 * was the answer. That has three consequences, and all three are defects:
 *
 *   - Production and the test suite disagreed. MySQL under a `_ci` collation
 *     treats "Bay 1" and "bay 1" as equal; SQLite compares bytes and does not.
 *     Every test asserted the semantics the product does not ship.
 *   - Two installs of the same version could behave differently, because the
 *     collation comes from the site's charset configuration.
 *   - The rule could not be unit-tested at all, because it did not exist in
 *     code — only in a column definition.
 *
 * Canonicalising here moves that decision into the Domain, where it can be
 * stated once, tested, and made identical on every engine.
 *
 * THE RULE: whitespace is collapsed and trimmed, then case is folded.
 *
 * CASE, NOT ACCENTS. "Bay 1" and "BAY 1" are the same bay; "café" and "cafe"
 * are two different names. Accent folding is deliberately NOT attempted: doing
 * it correctly is language-specific, and this product stores Arabic names where
 * naive folding of diacritics changes meaning rather than normalising it. A rule
 * that is narrow and exact is worth more than one that is broad and wrong.
 *
 * This is the same two-form idea PlateNumber already uses — a display value the
 * operator recognises, and a comparable value the system matches on — applied to
 * names. It is deliberately NOT the same class: a plate strips punctuation and
 * uppercases because plates are typed inconsistently, whereas a service name is
 * prose whose spacing and punctuation are meaningful.
 */
final readonly class ComparableName
{
    private function __construct(
        private string $value,
    ) {
    }

    /**
     * Builds the canonical form of a display name.
     *
     * Accepts any string, including one already canonical: the operation is
     * idempotent, so a caller never has to know whether the value it holds has
     * been through here before.
     */
    public static function from(string $name): self
    {
        $collapsed = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        return new self(mb_strtolower($collapsed));
    }

    /**
     * The value that is stored, indexed and matched on.
     */
    public function value(): string
    {
        return $this->value;
    }
}
