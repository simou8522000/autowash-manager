<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared\Aggregate;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The created/updated timestamp pair shared by every aggregate root.
 *
 * Pure infrastructure, extracted from Branch, Customer and Vehicle where it was
 * byte-identical. Timestamps are always UTC (ARCHITECTURE.md §10.5): touch()
 * normalises whatever it is given, and toUtc() is the single conversion point.
 *
 * `createdAt` is readonly — set once, in the using aggregate's constructor, and
 * never again. `updatedAt` advances on every recorded change via touch().
 *
 * The trait carries no identity and no lifecycle; it is only about when the
 * aggregate was created and last changed.
 */
trait HasTimestamps
{
    private readonly DateTimeImmutable $createdAt;

    private DateTimeImmutable $updatedAt;

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Advances updatedAt to the given moment, or now, in UTC.
     */
    private function touch(?DateTimeImmutable $now): void
    {
        $this->updatedAt = self::toUtc($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    private static function toUtc(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new DateTimeZone('UTC'));
    }
}
