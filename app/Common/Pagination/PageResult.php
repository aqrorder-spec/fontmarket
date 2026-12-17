<?php

declare(strict_types=1);

namespace Common\Pagination;

/**
 * Pagination result envelope for query services / ViewModels.
 *
 * @template T
 */
final class PageResult
{
    /**
     * @param list<T> $items
     */
    public function __construct(
        public readonly array $items,
        public readonly int $page,
        public readonly int $perPage,
        public readonly int $total,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function totalPages(): int
    {
        return (int) max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }

    public function hasPrevious(): bool
    {
        return $this->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->page < $this->totalPages();
    }
}
