<?php

declare(strict_types=1);

namespace Common\Pagination;

use InvalidArgumentException;

/**
 * Server-side pagination request with bounded page size and sort allowlist
 * (PRD §27.2 rules 6-7, PERF-DATA-01).
 */
final class PageRequest
{
    public const MAX_PER_PAGE = 100;
    public const DEFAULT_PER_PAGE = 24;
    /**
     * PM3-SHARED-01: a 20-digit `page` passes `is_natural`, `(int)` saturates
     * to PHP_INT_MAX and the offset multiplication overflowed to a float —
     * a TypeError out of a readonly value object on every paginated endpoint.
     * The ceiling is the perPage clamp's sibling (1e6 pages × 100 rows is
     * beyond any real dataset; raise the constant, never remove the clamp).
     */
    public const MAX_PAGE = 1_000_000;

    private function __construct(
        public readonly int $page,
        public readonly int $perPage,
        public readonly string $sort,
    ) {
    }

    /**
     * @param array{page?: mixed, perPage?: mixed, sort?: mixed} $query
     * @param list<string> $sortAllowlist
     */
    public static function fromQuery(array $query, array $sortAllowlist, string $defaultSort): self
    {
        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['perPage'] ?? self::DEFAULT_PER_PAGE);
        $sort    = (string) ($query['sort'] ?? $defaultSort);

        if ($page < 1) {
            $page = 1;
        }
        if ($page > self::MAX_PAGE) {
            $page = self::MAX_PAGE;
        }
        if ($perPage < 1) {
            $perPage = self::DEFAULT_PER_PAGE;
        }
        if ($perPage > self::MAX_PER_PAGE) {
            $perPage = self::MAX_PER_PAGE;
        }
        if ($sortAllowlist !== [] && ! in_array($sort, $sortAllowlist, true)) {
            throw new InvalidArgumentException(sprintf('Sort "%s" is not allowed.', $sort));
        }

        return new self($page, $perPage, $sort);
    }

    /**
     * Direct construction for non-HTTP callers (tests, background queries)
     * that already resolved page/perPage/sort and do not need query parsing.
     */
    public static function of(int $page, int $perPage, string $sort): self
    {
        return new self($page, $perPage, $sort);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }
}
