<?php

declare(strict_types=1);

namespace Tests\Support\Catalog;

use Modules\Catalog\Domain\Contracts\RelatedProductReadInterface;

/**
 * CAT-009 instrumentation: wraps ANY RelatedProductReadInterface (the real
 * SQL-backed DatabaseRelatedProductRead or a fake) and counts method
 * invocations, so the detail-budget regression gate can prove the related
 * fonts resolve through exactly ONE derived seam read — the budget stays
 * constant regardless of how many relatives the product has.
 *
 * The real seam's listPublishedRelated issues exactly ONE statement by
 * construction, so the method-call count is a faithful proxy for SQL
 * statement count on that seam.
 */
final class CountingRelatedProductRead implements RelatedProductReadInterface
{
    /** @var array<string, int> method name => invocation count */
    public array $calls = [];

    public function __construct(private readonly RelatedProductReadInterface $inner)
    {
    }

    public function callsOf(string $method): int
    {
        return $this->calls[$method] ?? 0;
    }

    public function reset(): void
    {
        $this->calls = [];
    }

    public function listPublishedRelated(int $productId, int $limit): array
    {
        $this->calls[__FUNCTION__] = ($this->calls[__FUNCTION__] ?? 0) + 1;

        return $this->inner->listPublishedRelated($productId, $limit);
    }
}
