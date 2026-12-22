<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Enums;

/**
 * Review moderation status machine (PRD §6.11 ENG; ADR-0026 §5).
 *
 * Machine (pre-moderation model — a submitted review starts pending and
 * is NOT publicly visible until a moderator approves it):
 *   pending  -> approved   (moderator approves; becomes public)
 *   pending  -> rejected   (moderator rejects; hidden, reason recorded)
 *   approved -> suspended  (moderator suspends a published review)
 *   suspended-> approved   (moderator re-instates)
 *
 * Soft deletion is orthogonal (reviews.deleted_at) and never a status
 * transition: moderation evidence is preserved, deleted rows are hidden
 * from all public queries. Every transition runs through a domain use
 * case (ModerateReview) validating actor, state and reason (PRD §6.3).
 *
 * The allowed-map is carried here (MAP) and enforced through
 * Common\State\TransitionGuard; drift between map keys and enum cases
 * is locked by Tests\Unit\Modules\Engagement\ReviewStatusTest.
 *
 * @covers ENG-001
 */
enum ReviewStatus: string
{
    /** Submitted, awaiting moderation — never publicly rendered. */
    case PENDING = 'pending';

    /** Approved — publicly visible (unless soft-deleted). */
    case APPROVED = 'approved';

    /** Rejected at moderation — hidden, reason preserved on the row. */
    case REJECTED = 'rejected';

    /** Suspended after publication — hidden, reason preserved on the row. */
    case SUSPENDED = 'suspended';

    /**
     * Allowed-map consumed by TransitionGuard (from-status => [to-status]).
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'pending'   => ['approved', 'rejected'],
        'approved'  => ['suspended'],
        'rejected'  => [],
        'suspended' => ['approved'],
    ];

    /** @return list<string> all case values (TransitionGuard::assertValidCase input) */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /** Public listing eligibility (PRD §6.11: deleted/suspended/pending never render). */
    public function isPubliclyVisible(): bool
    {
        return $this === self::APPROVED;
    }

    /** Owner-edit window: only a pending review may be edited (ADR-0026 §5). */
    public function isOwnerEditable(): bool
    {
        return $this === self::PENDING;
    }
}
