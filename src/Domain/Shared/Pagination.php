<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared;

use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * A bounded request for a page of results.
 *
 * Exists so that no repository method can be called without a limit. There is
 * deliberately no unbounded findAll() anywhere in this project: a query that is
 * fine against 50 branches becomes a memory exhaustion against 500,000
 * bookings, and the failure arrives on the customer's server, not ours
 * (ARCHITECTURE.md §16.4).
 *
 * MAX_PER_PAGE is a hard ceiling rather than a default. A caller asking for
 * 10,000 rows is either mistaken or building an export, and an export belongs
 * in a batched job.
 */
final readonly class Pagination
{
    public const MAX_PER_PAGE     = 200;
    public const DEFAULT_PER_PAGE = 20;

    private function __construct(
        public int $perPage,
        public int $offset,
    ) {
    }

    /**
     * @throws InvalidValueException
     */
    public static function of(int $perPage = self::DEFAULT_PER_PAGE, int $page = 1): self
    {
        if ($perPage < 1) {
            throw InvalidValueException::because('Pagination', 'per-page must be at least 1', (string) $perPage);
        }

        if ($perPage > self::MAX_PER_PAGE) {
            throw InvalidValueException::because(
                'Pagination',
                sprintf('per-page must not exceed %d; use a batched export for larger sets', self::MAX_PER_PAGE),
                (string) $perPage
            );
        }

        if ($page < 1) {
            throw InvalidValueException::because('Pagination', 'page must be at least 1', (string) $page);
        }

        return new self($perPage, ($page - 1) * $perPage);
    }

    /**
     * The first page at the maximum size. For internal enumeration of small sets.
     */
    public static function firstPage(int $perPage = self::DEFAULT_PER_PAGE): self
    {
        return self::of($perPage, 1);
    }

    public function page(): int
    {
        return intdiv($this->offset, $this->perPage) + 1;
    }
}
