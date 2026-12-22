<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Enums;

/**
 * Review-report resolution machine (PRD §6.11 ENG; ADR-0026 §6).
 *
 * Machine:
 *   open     -> dismissed  (moderator dismisses the report; review untouched)
 *   open     -> confirmed  (moderator confirms the violation; the review
 *                           status decision is a SEPARATE explicit action —
 *                           a report never auto-suspends a review)
 *
 * Resolved reports are immutable history (no dismissed -> open); a
 * reporter cannot re-open. One report per (review, reporter) is enforced
 * by the UNIQUE(review_id, reporter_id) constraint.
 *
 * @covers ENG-003
 */
enum ReviewReportStatus: string
{
    /** Awaiting moderation-queue triage. */
    case OPEN = 'open';

    /** Moderator judged the report not actionable. */
    case DISMISSED = 'dismissed';

    /** Moderator judged the report a violation. */
    case CONFIRMED = 'confirmed';

    /**
     * Allowed-map consumed by TransitionGuard (from-status => [to-status]).
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'open'      => ['dismissed', 'confirmed'],
        'dismissed' => [],
        'confirmed' => [],
    ];

    /** @return list<string> all case values (TransitionGuard::assertValidCase input) */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /** Moderation-queue predicate: open reports await triage. */
    public function isQueued(): bool
    {
        return $this === self::OPEN;
    }
}
