<?php

declare(strict_types=1);

namespace Tests\Support\Mysql;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;

/**
 * PM3-REM-01: a read-holding decorator over the REAL product repository —
 * the deterministic race coordinator for the Catalog mysql lanes (the
 * HoldingWebhookEventRepository pattern). After the configured read
 * (findById — the moderation lane; slugExists — the create lane) answers,
 * the child announces its OWN marker and waits for its PEER's marker, so
 * both writers provably hold the same stale read before either writes.
 * Without this hold the two children merely run back-to-back and the lane
 * proves the sequential path, not the race window.
 */
final class HoldingProductRepository implements ProductRepositoryInterface
{
    public function __construct(
        private readonly ProductRepositoryInterface $inner,
        private readonly string $holdAfter,
        private readonly string $ownMarker,
        private readonly string $peerMarker,
        private readonly int $holdMs = 10_000,
    ) {
    }

    public function insert(Product $product): int
    {
        return $this->inner->insert($product);
    }

    public function update(Product $product, int $expectedVersion): bool
    {
        return $this->inner->update($product, $expectedVersion);
    }

    public function findById(int $id): ?Product
    {
        $row = $this->inner->findById($id);

        if ($this->holdAfter === 'findById') {
            $this->hold();
        }

        return $row;
    }

    public function findBySlug(string $slug): ?Product
    {
        return $this->inner->findBySlug($slug);
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $exists = $this->inner->slugExists($slug, $ignoreId);

        // Hold only on the FREE answer — the pre-check that lets the writer
        // proceed into the insert (a taken slug never reaches the race).
        if ($this->holdAfter === 'slugExists' && ! $exists) {
            $this->hold();
        }

        return $exists;
    }

    public function listPublished(array $filters, PageRequest $page): PageResult
    {
        return $this->inner->listPublished($filters, $page);
    }

    public function findPublishedBySlug(string $slug): ?array
    {
        return $this->inner->findPublishedBySlug($slug);
    }

    public function findPublishedById(int $productId): ?array
    {
        return $this->inner->findPublishedById($productId);
    }

    public function findPublishedByIds(array $productIds): array
    {
        return $this->inner->findPublishedByIds($productIds);
    }

    public function listByCreator(int $creatorUserId, PageRequest $page, ?array $statuses = null): PageResult
    {
        return $this->inner->listByCreator($creatorUserId, $page, $statuses);
    }

    public function listForModeration(array $statuses, PageRequest $page): PageResult
    {
        return $this->inner->listForModeration($statuses, $page);
    }

    private function hold(): void
    {
        touch($this->ownMarker);

        $deadline = microtime(true) + $this->holdMs / 1000;

        while (! file_exists($this->peerMarker) && microtime(true) < $deadline) {
            clearstatcache();
            usleep(20_000);
        }
    }
}
