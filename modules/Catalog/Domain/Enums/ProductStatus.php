<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Enums;

/**
 * Font family product status machine (CAT-007; PRD §6.3 "Status produk").
 *
 * Mainline: draft → submitted → under_review → approved → published → archived.
 * Alternatives (PRD verbatim):
 *   under_review → changes_requested → draft | submitted
 *   under_review → rejected
 *   published → suspended (by moderator/admin)
 *   suspended → under_review | published (authorized roles only)
 *
 * The allowed-map is carried here (TRANSITIONS) and enforced through
 * Common\State\TransitionGuard; transitions run ONLY through domain use cases
 * which validate actor, current state, and reason (PRD §6.3 note). Drift
 * between the map keys and the enum cases is locked by the unit test
 * Tests\Unit\Modules\Catalog\ProductStatusTransitionsTest.
 *
 * @covers CAT-007
 */
enum ProductStatus: string
{
    /** Creator's working state; never visible to the public catalog (CAT-001). */
    case DRAFT = 'draft';

    /** Creator handed the product to moderation (CAT-007). */
    case SUBMITTED = 'submitted';

    /** A moderator picked the submission up for review. */
    case UNDER_REVIEW = 'under_review';

    /** Moderator asked for changes; creator edits then resubmits. */
    case CHANGES_REQUESTED = 'changes_requested';

    /** Moderation approved; waiting for publish. */
    case APPROVED = 'approved';

    /** Publicly visible state (the only public state — invariant 1). */
    case PUBLISHED = 'published';

    /** Temporarily hidden by moderation; can return to review or publish. */
    case SUSPENDED = 'suspended';

    /** Moderation terminal decision; PRD defines no outgoing edge. */
    case REJECTED = 'rejected';

    /** Retired terminal state; PRD defines no outgoing edge. */
    case ARCHIVED = 'archived';

    /**
     * Allowed-map consumed by TransitionGuard (from-status => [to-status]).
     *
     * Keys and values are plain status strings because TransitionGuard works
     * on string keys; drift against the enum cases is locked by unit test.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        'draft'             => ['submitted'],
        'submitted'         => ['under_review'],
        'under_review'      => ['approved', 'rejected', 'changes_requested'],
        'changes_requested' => ['draft', 'submitted'],
        'approved'          => ['published'],
        'published'         => ['archived', 'suspended'],
        'suspended'         => ['under_review', 'published'],
        'rejected'          => [],
        'archived'          => [],
    ];

    /**
     * @return list<string> all case values (TransitionGuard::assertValidCase input)
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Targets a moderation decision may move an under_review product into
     * (CAT-007 decide surface: approve / reject / request-changes).
     *
     * @return list<string>
     */
    public static function moderationTargets(): array
    {
        return [
            self::APPROVED->value,
            self::REJECTED->value,
            self::CHANGES_REQUESTED->value,
        ];
    }

    /**
     * States a suspended product may be resolved into (authorized roles only).
     *
     * @return list<string>
     */
    public static function suspensionTargets(): array
    {
        return [
            self::UNDER_REVIEW->value,
            self::PUBLISHED->value,
        ];
    }

    /**
     * Public catalog visibility (CAT-007 acceptance: only eligible statuses
     * may appear publicly). REA-MAP invariant 1: "Public catalog = published
     * + not suspended + eligible creator + asset/metadata conditions" — the
     * status-side gate is exactly `published` (reachable only via approved).
     */
    public function isPubliclyVisible(): bool
    {
        return $this === self::PUBLISHED;
    }

    /**
     * States in which the creator may edit product content (CAT-001 drafts +
     * changes_requested rework; PRD is silent on editing other states and
     * no such rule is invented here).
     */
    public function isEditable(): bool
    {
        return $this === self::DRAFT || $this === self::CHANGES_REQUESTED;
    }

    /**
     * Awaiting a moderation decision (moderation queue scope).
     */
    public function awaitsModeration(): bool
    {
        return $this === self::SUBMITTED || $this === self::UNDER_REVIEW;
    }

    public function isTerminal(): bool
    {
        return $this === self::REJECTED || $this === self::ARCHIVED;
    }
}
