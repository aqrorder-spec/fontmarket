<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Engagement\Application\Contracts\ReviewQueryInterface;
use Modules\Engagement\Application\DTO\RatingSummary;
use Modules\Engagement\Application\DTO\ReviewView;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Enums\ReviewStatus;

/**
 * Review read side (PRD §6.11 ENG; ADR-0026).
 *
 * Orchestration only — SQL lives in the repository (the
 * NoRawDbCallsInApplicationQueriesTest layering floor). Public lanes
 * return ONLY approved, non-deleted reviews joined with the reviewer
 * display label; moderation internals and reporter identity never
 * surface (instruction §10).
 *
 * The rating summary is COMPUTED from the repository's rating counts on
 * every read (ADR-0026 §8 — never materialized, so moderation, soft
 * deletion and restoration are always immediately consistent).
 *
 * @covers ENG-001
 */
final class ReviewQuery implements ReviewQueryInterface
{
    public function __construct(
        private readonly ReviewRepositoryInterface $reviews,
    ) {
    }

    /**
     * @return PageResult<ReviewView>
     */
    public function listPublicForProduct(int $productId, PageRequest $page): PageResult
    {
        $total = $this->reviews->countPublicForProduct($productId);

        $rows = $this->reviews->listPublicForProduct($productId, $page->page, $page->perPage);

        return new PageResult(
            array_map(static fn (array $row): ReviewView => ReviewView::fromRow($row), $rows),
            $page->page,
            $page->perPage,
            $total,
        );
    }

    public function ratingSummary(int $productId): RatingSummary
    {
        // rating => count over the product's PUBLIC reviews.
        $counts = $this->reviews->ratingCountsForProduct($productId);

        $total = array_sum($counts);
        $stars = 0;

        foreach ($counts as $rating => $count) {
            $stars += $rating * $count;
        }

        return RatingSummary::fromRow([
            'product_id'     => $productId,
            'average_rating' => $total > 0 ? round($stars / $total, 2) : 0.0,
            'total_reviews'  => $total,
            'rating_1_count' => $counts[1] ?? 0,
            'rating_2_count' => $counts[2] ?? 0,
            'rating_3_count' => $counts[3] ?? 0,
            'rating_4_count' => $counts[4] ?? 0,
            'rating_5_count' => $counts[5] ?? 0,
        ]);
    }

    public function findOwnReview(int $buyerId, int $productId): ?array
    {
        $own = $this->reviews->findByBuyerProduct($buyerId, $productId);

        // Owner-withdrawn reviews leave the owner's surface too: deletion
        // is final from the buyer's perspective (the evidence row stays
        // for moderation, but it is never rendered — PRD §6.11).
        if ($own === null || $own->deletedAt !== null) {
            return null;
        }

        return [
            'id'       => $own->id,
            'rating'   => $own->rating,
            'title'    => $own->title,
            'body'     => $own->body,
            'status'   => $own->status->value,
            'editable' => ReviewStatus::PENDING === $own->status,
            'visible'  => $own->isVisible(),
        ];
    }

    public function productIdOf(int $reviewId): ?int
    {
        return $this->reviews->find($reviewId)?->productId;
    }
}
