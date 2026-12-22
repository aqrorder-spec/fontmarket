<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\DTO;

/**
 * Public review view row (ENG read side; joined reviews + users
 * reviewer-label projection).
 *
 * Carries ONLY public fields: moderation internals (reasons, moderator
 * ids, suspended/rejected state) and reporter identity NEVER surface
 * here (PRD §6.11; instruction §10). Reviewer identity is a display
 * label resolved by the query side, not a trust boundary.
 *
 * @covers ENG-001
 */
final class ReviewView
{
    private function __construct(
        public readonly int $id,
        public readonly int $productId,
        public readonly int $buyerId,
        public readonly string $reviewerLabel,
        public readonly int $rating,
        public readonly ?string $title,
        public readonly string $body,
        public readonly string $createdAt,
        public readonly ?string $updatedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row joined projection row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            productId: (int) ($row['product_id'] ?? 0),
            buyerId: (int) ($row['buyer_id'] ?? 0),
            reviewerLabel: (string) ($row['reviewer_label'] ?? 'Anonymous buyer'),
            rating: (int) ($row['rating'] ?? 0),
            title: $row['title'] ?? null,
            body: (string) ($row['body'] ?? ''),
            createdAt: (string) ($row['created_at'] ?? ''),
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'product_id'     => $this->productId,
            'buyer_id'       => $this->buyerId,
            'reviewer_label' => $this->reviewerLabel,
            'rating'         => $this->rating,
            'title'          => $this->title,
            'body'           => $this->body,
            'created_at'     => $this->createdAt,
            'updated_at'     => $this->updatedAt,
        ];
    }
}
