<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Entities;

use InvalidArgumentException;
use Modules\Engagement\Config\EngagementRules;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Domain\Exceptions\InvalidReviewStatus;

/**
 * Review aggregate root (PRD §6.11 ENG; `reviews` row; ADR-0026).
 *
 * Shape invariants live here (validated once on construction from any
 * row — inserts and hydration alike): rating is a whole 1..5 star value
 * (EngagementRules), title/body lengths are bounded, and ownership is
 * immutable — buyer_id and product_id are fixed at submission and no
 * update path ever carries them.
 *
 * State transitions are TransitionGuard-validated (PRD §6.3: transitions
 * through domain use cases only): approve/reject/suspend run through
 * ModerateReview; soft deletion is the owner's hide mechanism and never
 * erases the row (moderation evidence preserved).
 *
 * Immutable-by-construction with `with*` transitions (house entity
 * convention); pure PHP (no CI4 dependencies) per ARCHITECTURE.md.
 *
 * @covers ENG-001
 */
final class Review
{
    /**
     * @param string|null   $createdAt        'Y-m-d H:i:s'
     * @param string|null   $updatedAt        'Y-m-d H:i:s'
     * @param string|null   $deletedAt        soft-delete marker (hidden everywhere)
     * @param int|null      $moderatedBy      users.id of the last moderator
     * @param string|null   $moderatedAt      'Y-m-d H:i:s'
     */
    private function __construct(
        public readonly ?int $id,
        public readonly int $productId,
        public readonly int $buyerId,
        public readonly int $rating,
        public readonly ?string $title,
        public readonly string $body,
        public readonly ReviewStatus $status,
        public readonly ?string $moderationReason,
        public readonly ?int $moderatedBy,
        public readonly ?string $moderatedAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?string $deletedAt,
    ) {
        if ($rating < EngagementRules::RATING_MIN || $rating > EngagementRules::RATING_MAX) {
            throw new InvalidArgumentException(sprintf(
                'Rating must be whole stars between %d and %d.',
                EngagementRules::RATING_MIN,
                EngagementRules::RATING_MAX,
            ));
        }

        if ($productId < 1 || $buyerId < 1) {
            throw new InvalidArgumentException('Review product and buyer ids must be positive.');
        }

        $trimmedTitle = $title === null ? null : trim($title);

        if ($trimmedTitle !== null && mb_strlen($trimmedTitle) > EngagementRules::REVIEW_TITLE_MAX_LENGTH) {
            throw new InvalidArgumentException('Review title exceeds the maximum length.');
        }

        $trimmedBody = trim($body);

        if ($trimmedBody === ''
            || mb_strlen($trimmedBody) < EngagementRules::REVIEW_BODY_MIN_LENGTH
            || mb_strlen($trimmedBody) > EngagementRules::REVIEW_BODY_MAX_LENGTH) {
            throw new InvalidArgumentException('Review body is missing or outside its length bounds.');
        }
    }

    /**
     * Buyer submission path (status starts pending — pre-moderation,
     * ADR-0026 §5; buyerId ALWAYS comes from the authenticated actor,
     * never a client field).
     */
    public static function submit(
        int $productId,
        int $buyerId,
        int $rating,
        ?string $title,
        string $body,
    ): self {
        return new self(
            id: null,
            productId: $productId,
            buyerId: $buyerId,
            rating: $rating,
            title: $title,
            body: $body,
            status: ReviewStatus::PENDING,
            moderationReason: null,
            moderatedBy: null,
            moderatedAt: null,
            createdAt: null,
            updatedAt: null,
            deletedAt: null,
        );
    }

    /**
     * Repository hydration seam (::fromRow, CONVENTIONS.md DTO naming).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            productId: (int) ($row['product_id'] ?? 0),
            buyerId: (int) ($row['buyer_id'] ?? 0),
            rating: (int) ($row['rating'] ?? 0),
            title: $row['title'] ?? null,
            body: (string) ($row['body'] ?? ''),
            status: ReviewStatus::from((string) ($row['status'] ?? ReviewStatus::PENDING->value)),
            moderationReason: $row['moderation_reason'] ?? null,
            moderatedBy: isset($row['moderated_by']) && $row['moderated_by'] !== null ? (int) $row['moderated_by'] : null,
            moderatedAt: $row['moderated_at'] ?? null,
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
            deletedAt: $row['deleted_at'] ?? null,
        );
    }

    /**
     * CI4 4.7 DataConverter seam (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * Owner edit of content fields only (ADR-0026 §5: permitted while the
     * review is still pending; product id, buyer id and moderation state
     * are structurally unchangeable — they are not parameters here).
     */
    public function updateContent(int $rating, ?string $title, string $body): self
    {
        if ($this->deletedAt !== null) {
            throw InvalidReviewStatus::notEditable('deleted');
        }

        if (! $this->status->isOwnerEditable()) {
            throw InvalidReviewStatus::notEditable($this->status->value);
        }

        return new self(
            $this->id,
            $this->productId,
            $this->buyerId,
            $rating,
            $title,
            $body,
            $this->status,
            $this->moderationReason,
            $this->moderatedBy,
            $this->moderatedAt,
            $this->createdAt,
            $this->updatedAt,
            $this->deletedAt,
        );
    }

    /**
     * Moderation decision (ModerateReview use case — actor permission and
     * target-state legality are validated there; the entity enforces the
     * state machine and the reason floor for reject/suspend).
     */
    public function moderate(ReviewStatus $targetStatus, string $reason, int $moderatorId, string $moderatedAt): self
    {
        \Common\State\TransitionGuard::assert(
            $this->status,
            $targetStatus,
            ReviewStatus::MAP,
            'review',
        );

        if ($this->deletedAt !== null) {
            throw new InvalidArgumentException('A deleted review cannot be moderated.');
        }

        $needsReason = $targetStatus === ReviewStatus::REJECTED || $targetStatus === ReviewStatus::SUSPENDED;
        $nextReason  = null;

        if ($needsReason) {
            $trimmed = trim($reason);

            if ($trimmed === '' || mb_strlen($trimmed) > EngagementRules::MODERATION_REASON_MAX_LENGTH) {
                throw new InvalidArgumentException('Rejection and suspension require a reason within the length bound.');
            }

            $nextReason = $trimmed;
        }

        return new self(
            $this->id,
            $this->productId,
            $this->buyerId,
            $this->rating,
            $this->title,
            $this->body,
            $targetStatus,
            $nextReason,
            $moderatorId,
            $moderatedAt,
            $this->createdAt,
            $this->updatedAt,
            $this->deletedAt,
        );
    }

    /**
     * Owner soft delete (DeleteOwnReview): hides the review from every
     * public query while preserving the row as moderation evidence.
     */
    public function softDelete(string $deletedAt): self
    {
        if ($this->deletedAt !== null) {
            throw new InvalidArgumentException('The review is already deleted.');
        }

        return new self(
            $this->id,
            $this->productId,
            $this->buyerId,
            $this->rating,
            $this->title,
            $this->body,
            $this->status,
            $this->moderationReason,
            $this->moderatedBy,
            $this->moderatedAt,
            $this->createdAt,
            $this->updatedAt,
            $deletedAt,
        );
    }

    /**
     * Public visibility predicate (PRD §6.11: deleted, suspended and
     * pending-moderation reviews must never render).
     */
    public function isVisible(): bool
    {
        return $this->deletedAt === null && $this->status->isPubliclyVisible();
    }

    /** Object-level ownership floor (IDOR, RBAC-REQ-04). */
    public function isOwnedBy(int $userId): bool
    {
        return $this->buyerId === $userId;
    }

    /**
     * Insert row for the persistence layer (the entity owns its column
     * mapping; moderation columns are authored by transitions only).
     *
     * @return array<string, mixed>
     */
    public function toInsertRow(): array
    {
        return [
            'product_id' => $this->productId,
            'buyer_id'   => $this->buyerId,
            'rating'     => $this->rating,
            'title'      => $this->title !== null && trim($this->title) !== '' ? trim($this->title) : null,
            'body'       => trim($this->body),
            'status'     => $this->status->value,
        ];
    }

    /**
     * Full row for moderation transitions (ModerateReview persistence).
     *
     * @return array<string, mixed>
     */
    public function toModerationRow(): array
    {
        return [
            'rating'            => $this->rating,
            'title'             => $this->title,
            'body'              => $this->body,
            'status'            => $this->status->value,
            'moderation_reason' => $this->moderationReason,
            'moderated_by'      => $this->moderatedBy,
            'moderated_at'      => $this->moderatedAt,
        ];
    }

    /**
     * Owner-content update row (UpdateOwnReview persistence).
     *
     * @return array<string, mixed>
     */
    public function toContentUpdateRow(): array
    {
        return [
            'rating' => $this->rating,
            'title'  => $this->title !== null && trim($this->title) !== '' ? trim($this->title) : null,
            'body'   => trim($this->body),
        ];
    }

    /**
     * ViewModel-safe payload (reviewer identity is resolved by the query
     * side; the entity carries only ids).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'product_id'        => $this->productId,
            'buyer_id'          => $this->buyerId,
            'rating'            => $this->rating,
            'title'             => $this->title,
            'body'              => $this->body,
            'status'            => $this->status->value,
            'moderation_reason' => $this->moderationReason,
            'moderated_by'      => $this->moderatedBy,
            'moderated_at'      => $this->moderatedAt,
            'created_at'        => $this->createdAt,
            'updated_at'        => $this->updatedAt,
            'deleted_at'        => $this->deletedAt,
        ];
    }
}
