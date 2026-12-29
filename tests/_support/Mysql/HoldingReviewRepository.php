<?php

declare(strict_types=1);

namespace Tests\Support\Mysql;

use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;

/**
 * PM4-REM-01: a read-holding decorator over the REAL review repository —
 * the deterministic race coordinator for the Engagement mysql lanes (the
 * HoldingProductRepository pattern). After the configured read answers, the
 * child announces its OWN marker and waits for its PEER's marker, so both
 * writers provably hold the same stale read before either writes:
 *
 *   find               — the moderation lane and the owner-edit lane (the
 *                        command's state check rides this read);
 *   findByBuyerProduct — the submit lane's advisory duplicate pre-check
 *                        (hold only on the FREE answer: a taken slot never
 *                        reaches the race).
 *
 * Without this hold the two children merely run back-to-back and the lane
 * proves the sequential path, not the race window (the PM3-REM-01 lesson).
 */
final class HoldingReviewRepository implements ReviewRepositoryInterface
{
    public function __construct(
        private readonly ReviewRepositoryInterface $inner,
        private readonly string $holdAfter,
        private readonly string $ownMarker,
        private readonly string $peerMarker,
        private readonly int $holdMs = 10_000,
    ) {
    }

    public function find(int $reviewId): ?Review
    {
        $row = $this->inner->find($reviewId);

        if ($this->holdAfter === 'find') {
            $this->hold();
        }

        return $row;
    }

    public function findByBuyerProduct(int $buyerId, int $productId): ?Review
    {
        $row = $this->inner->findByBuyerProduct($buyerId, $productId);

        if ($this->holdAfter === 'findByBuyerProduct' && $row === null) {
            $this->hold();
        }

        return $row;
    }

    public function insert(Review $review): Review
    {
        return $this->inner->insert($review);
    }

    public function updateContent(Review $review, ReviewStatus $expectedStatus): bool
    {
        return $this->inner->updateContent($review, $expectedStatus);
    }

    public function updateModeration(Review $review, ReviewStatus $expectedStatus): bool
    {
        return $this->inner->updateModeration($review, $expectedStatus);
    }

    public function markDeleted(int $reviewId, string $deletedAt): bool
    {
        return $this->inner->markDeleted($reviewId, $deletedAt);
    }

    public function listPublicForProduct(int $productId, int $page, int $perPage): array
    {
        return $this->inner->listPublicForProduct($productId, $page, $perPage);
    }

    public function countPublicForProduct(int $productId): int
    {
        return $this->inner->countPublicForProduct($productId);
    }

    public function ratingCountsForProduct(int $productId): array
    {
        return $this->inner->ratingCountsForProduct($productId);
    }

    public function listForModeration(?array $statuses, int $page, int $perPage): array
    {
        return $this->inner->listForModeration($statuses, $page, $perPage);
    }

    public function countForModeration(?array $statuses): int
    {
        return $this->inner->countForModeration($statuses);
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
