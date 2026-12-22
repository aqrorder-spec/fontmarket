<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\DTO;

/**
 * Rating summary over a product's publicly visible reviews (PRD §6.11:
 * the aggregate may be materialized but the reviews stay the source of
 * truth; ADR-0026 §8 decides AGAINST materialization — this DTO is
 * computed COUNT/GROUP BY over the review rows on each read, so
 * moderation, soft deletion and restoration are always immediately
 * consistent and no cache-invalidation surface exists).
 *
 * @covers ENG-001
 */
final class RatingSummary
{
    private function __construct(
        public readonly int $productId,
        public readonly float $averageRating,
        public readonly int $totalReviews,
        public readonly int $rating1Count,
        public readonly int $rating2Count,
        public readonly int $rating3Count,
        public readonly int $rating4Count,
        public readonly int $rating5Count,
    ) {
    }

    /**
     * @param array<string, mixed> $summary computed aggregate payload
     */
    public static function fromRow(array $summary): self
    {
        return new self(
            productId: (int) ($summary['product_id'] ?? 0),
            averageRating: (float) ($summary['average_rating'] ?? 0.0),
            totalReviews: (int) ($summary['total_reviews'] ?? 0),
            rating1Count: (int) ($summary['rating_1_count'] ?? 0),
            rating2Count: (int) ($summary['rating_2_count'] ?? 0),
            rating3Count: (int) ($summary['rating_3_count'] ?? 0),
            rating4Count: (int) ($summary['rating_4_count'] ?? 0),
            rating5Count: (int) ($summary['rating_5_count'] ?? 0),
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'product_id'      => $this->productId,
            'average_rating'  => round($this->averageRating, 2),
            'total_reviews'   => $this->totalReviews,
            'rating_1_count'  => $this->rating1Count,
            'rating_2_count'  => $this->rating2Count,
            'rating_3_count'  => $this->rating3Count,
            'rating_4_count'  => $this->rating4Count,
            'rating_5_count'  => $this->rating5Count,
        ];
    }
}
