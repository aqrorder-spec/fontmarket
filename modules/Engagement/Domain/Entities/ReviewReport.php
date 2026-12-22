<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Entities;

use Common\State\TransitionGuard;
use InvalidArgumentException;
use Modules\Engagement\Config\EngagementRules;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;

/**
 * ReviewReport entity (PRD §6.11 ENG; `review_reports` row; ADR-0026 §6).
 *
 * A report joins the moderation queue and NEVER auto-suspends a review:
 * resolution (dismiss/confirm) is an explicit moderator decision, and a
 * confirmed violation still leaves the review-status decision to
 * ModerateReview. One report per (review, reporter) is enforced by the
 * UNIQUE(review_id, reporter_id) table constraint — the entity re-checks
 * shape only.
 *
 * Immutable-by-construction with the resolve() transition (house
 * convention); pure PHP per ARCHITECTURE.md.
 *
 * @covers ENG-003
 */
final class ReviewReport
{
    private function __construct(
        public readonly ?int $id,
        public readonly int $reviewId,
        public readonly int $reporterId,
        public readonly string $reason,
        public readonly ?string $details,
        public readonly ReviewReportStatus $status,
        public readonly ?int $moderatedBy,
        public readonly ?string $moderationReason,
        public readonly ?string $moderatedAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($reviewId < 1 || $reporterId < 1) {
            throw new InvalidArgumentException('Report review and reporter ids must be positive.');
        }

        $trimmedReason = trim($reason);

        if ($trimmedReason === ''
            || mb_strlen($trimmedReason) > EngagementRules::REPORT_REASON_MAX_LENGTH) {
            throw new InvalidArgumentException('Report reason is missing or exceeds the maximum length.');
        }

        if ($details !== null && mb_strlen($details) > EngagementRules::REPORT_DETAILS_MAX_LENGTH) {
            throw new InvalidArgumentException('Report details exceed the maximum length.');
        }
    }

    /**
     * Reporter submission path (status starts open — queue member).
     */
    public static function file(int $reviewId, int $reporterId, string $reason, ?string $details): self
    {
        return new self(
            id: null,
            reviewId: $reviewId,
            reporterId: $reporterId,
            reason: $reason,
            details: $details,
            status: ReviewReportStatus::OPEN,
            moderatedBy: null,
            moderationReason: null,
            moderatedAt: null,
            createdAt: null,
            updatedAt: null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            reviewId: (int) ($row['review_id'] ?? 0),
            reporterId: (int) ($row['reporter_id'] ?? 0),
            reason: (string) ($row['reason'] ?? ''),
            details: $row['details'] ?? null,
            status: ReviewReportStatus::from((string) ($row['status'] ?? ReviewReportStatus::OPEN->value)),
            moderatedBy: isset($row['moderated_by']) && $row['moderated_by'] !== null ? (int) $row['moderated_by'] : null,
            moderationReason: $row['moderation_reason'] ?? null,
            moderatedAt: $row['moderated_at'] ?? null,
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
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
     * Moderator resolution (ModerateReviewReport use case). Resolved
     * reports are immutable history — re-resolution throws.
     */
    public function resolve(
        ReviewReportStatus $targetStatus,
        int $moderatorId,
        string $reason,
        string $moderatedAt,
    ): self {
        TransitionGuard::assert($this->status, $targetStatus, ReviewReportStatus::MAP, 'review_report');

        $trimmed = trim($reason);

        if ($trimmed === '' || mb_strlen($trimmed) > EngagementRules::MODERATION_REASON_MAX_LENGTH) {
            throw new InvalidArgumentException('Report resolution requires a reason within the length bound.');
        }

        return new self(
            $this->id,
            $this->reviewId,
            $this->reporterId,
            $this->reason,
            $this->details,
            $targetStatus,
            $moderatorId,
            $trimmed,
            $moderatedAt,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /** Queue predicate (moderation-queue listing). */
    public function isQueued(): bool
    {
        return $this->status->isQueued();
    }

    /**
     * Insert row for the persistence layer.
     *
     * @return array<string, mixed>
     */
    public function toInsertRow(): array
    {
        return [
            'review_id'   => $this->reviewId,
            'reporter_id' => $this->reporterId,
            'reason'      => trim($this->reason),
            'details'     => $this->details !== null && trim($this->details) !== '' ? trim($this->details) : null,
            'status'      => $this->status->value,
        ];
    }

    /**
     * Resolution row (ModerateReviewReport persistence).
     *
     * @return array<string, mixed>
     */
    public function toResolutionRow(): array
    {
        return [
            'status'            => $this->status->value,
            'moderated_by'      => $this->moderatedBy,
            'moderation_reason' => $this->moderationReason,
            'moderated_at'      => $this->moderatedAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'review_id'         => $this->reviewId,
            'reporter_id'       => $this->reporterId,
            'reason'            => $this->reason,
            'details'           => $this->details,
            'status'            => $this->status->value,
            'moderation_reason' => $this->moderationReason,
            'created_at'        => $this->createdAt,
        ];
    }
}
