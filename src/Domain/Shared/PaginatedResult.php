<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Shared;

/**
 * A page of results together with the total matching count.
 *
 * The total is carried alongside the items because a caller rendering a list
 * needs both, and asking for them separately means the two queries can disagree
 * when rows change between them.
 *
 * @template T
 */
final readonly class PaginatedResult
{
    /**
     * @param list<T> $items
     */
    private function __construct(
        public array $items,
        public int $total,
        public Pagination $pagination,
    ) {
    }

    /**
     * @template TItem
     *
     * @param list<TItem> $items
     *
     * @return self<TItem>
     */
    public static function of(array $items, int $total, Pagination $pagination): self
    {
        return new self($items, max(0, $total), $pagination);
    }

    /**
     * @return self<T>
     */
    public static function empty(Pagination $pagination): self
    {
        /** @var self<T> */
        return new self([], 0, $pagination);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function totalPages(): int
    {
        if (0 === $this->total) {
            return 0;
        }

        return (int) ceil($this->total / $this->pagination->perPage);
    }

    public function hasMore(): bool
    {
        return $this->pagination->offset + count($this->items) < $this->total;
    }
}
