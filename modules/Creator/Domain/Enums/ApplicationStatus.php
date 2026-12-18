<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Enums;

/**
 * Creator application status machine (CRT-001).
 *
 * The PRD defines an explicit status machine only for products (§6.3);
 * for creator applications it is silent, so this fallback machine is used:
 *   submitted -> under_review -> approved | rejected
 *   approved -> suspended
 * Transitions are validated by Common\State\TransitionGuard with the
 * allowed-map in Modules\Creator\Domain\State\ApplicationTransitions
 * and may only be executed through domain use cases (PRD §6.3 note).
 *
 * @covers CRT-001
 */
enum ApplicationStatus: string
{
    /** Applicant has submitted the application (initial state). */
    case SUBMITTED = 'submitted';

    /** A reviewer has picked the application up for review. */
    case UNDER_REVIEW = 'under_review';

    /** Application approved; user becomes an eligible creator (CRT-003). */
    case APPROVED = 'approved';

    /** Application rejected; applicant may submit a new application (PRD silent on re-apply window). */
    case REJECTED = 'rejected';

    /** Creator suspended by decision; public store hidden (CRT-003, CRT-002). */
    case SUSPENDED = 'suspended';

    /**
     * Terminal states: no outgoing transition is allowed in the MVP map.
     */
    public function isTerminal(): bool
    {
        return $this === self::REJECTED || $this === self::SUSPENDED;
    }

    /**
     * True when the application holder is an eligible (publicly visible) creator.
     */
    public function grantsCreatorRights(): bool
    {
        return $this === self::APPROVED;
    }

    /**
     * @return list<string> All case values (TransitionGuard::assertValidCase input).
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
