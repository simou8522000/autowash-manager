<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Branch;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * A stable, URL-safe branch identifier.
 *
 * STABILITY IS THE POINT. A slug is generated once, from the name, and never
 * changes afterwards — renaming "Jeddah North" to "Jeddah Al-Rawdah" leaves the
 * slug as `jeddah-north`.
 *
 * That looks untidy and is deliberate. The slug appears in shortcode
 * attributes, REST paths, saved reports and links customers have bookmarked.
 * Regenerating it on rename would silently break every one of them, and the
 * operator renaming a branch has no way to know that is happening. A slug that
 * no longer matches the name is a cosmetic annoyance; a slug that changes is a
 * broken integration.
 *
 * Note: this is a value object with no `withName()`-style derivation for
 * exactly that reason. Changing a slug requires constructing a new one
 * explicitly, which is a decision an operator has to make on purpose.
 */
final readonly class Slug
{
    private const MAX_LENGTH = 60;

    private function __construct(
        public string $value,
    ) {
    }

    /**
     * @throws InvalidValueException
     */
    public static function fromString(string $slug): self
    {
        $trimmed = strtolower(trim($slug));

        if ('' === $trimmed) {
            throw InvalidValueException::because('Branch slug', 'must not be empty');
        }

        if (strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidValueException::because(
                'Branch slug',
                sprintf('must not exceed %d characters', self::MAX_LENGTH),
                $slug
            );
        }

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $trimmed) !== 1) {
            throw InvalidValueException::because(
                'Branch slug',
                'must contain only lowercase letters, digits and single hyphens, '
                . 'and must not start or end with a hyphen',
                $slug
            );
        }

        return new self($trimmed);
    }

    /**
     * Derives a slug from a branch name.
     *
     * Called ONCE, at creation. Never on rename — see the class docblock.
     *
     * Transliteration is deliberately not attempted. A name written in Arabic
     * or Cyrillic reduces to nothing usable, so rather than emit a mangled
     * approximation this throws and requires an explicit slug. Silently
     * producing `branch-1` would give every non-Latin branch a meaningless URL.
     *
     * @throws InvalidValueException When the name yields no usable slug.
     */
    public static function fromName(string $name): self
    {
        $lowered = strtolower(trim($name));

        // Collapse anything that is not a-z or 0-9 into single hyphens.
        $slug = preg_replace('/[^a-z0-9]+/', '-', $lowered) ?? '';
        $slug = trim($slug, '-');

        if ('' === $slug) {
            throw InvalidValueException::because(
                'Branch slug',
                'could not be derived from the branch name; provide one explicitly',
                $name
            );
        }

        if (strlen($slug) > self::MAX_LENGTH) {
            $slug = rtrim(substr($slug, 0, self::MAX_LENGTH), '-');
        }

        return self::fromString($slug);
    }

    /**
     * Returns a new slug with a numeric suffix, for resolving a collision.
     *
     * Used by the application layer when a derived slug is already taken. The
     * repository owns uniqueness; this only produces the candidate.
     *
     * @throws InvalidValueException
     */
    public function withSuffix(int $suffix): self
    {
        $suffixed = '-' . $suffix;
        $base     = $this->value;

        if (strlen($base) + strlen($suffixed) > self::MAX_LENGTH) {
            $base = rtrim(substr($base, 0, self::MAX_LENGTH - strlen($suffixed)), '-');
        }

        return self::fromString($base . $suffixed);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
