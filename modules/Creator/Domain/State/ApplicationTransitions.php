<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\State;

use Modules\Creator\Domain\Enums\ApplicationStatus;

/**
 * Allowed-map for the creator application status machine (CRT-001, PRD §6.3 note).
 *
 * Keys and values are plain status strings because TransitionGuard works on
 * string keys; drift against ApplicationStatus is locked by the unit test
 * Tests\Unit\Modules\Creator\ApplicationStatusTransitionsTest.
 *
 * Machine (PRD defines no creator-application machine; fallback per REA-MAP §4.2):
 *   submitted    -> under_review
 *   under_review -> approved | rejected
 *   approved     -> suspended
 *   rejected     -> (terminal)
 *   suspended    -> (terminal; reinstatement TBD - PRD silent)
 *
 * @covers CRT-001 CRT-003
 */
final class ApplicationTransitions
{
    /**
     * @var array<string, list<string>> from-status => [to-status]
     */
    public const MAP = [
        'submitted'    => ['under_review'],
        'under_review' => ['approved', 'rejected'],
        'approved'     => ['suspended'],
        'rejected'     => [],
        'suspended'    => [],
    ];

    /**
     * Target states a decision use case may move an application into
     * (admin/moderator decision surface, CRT-003).
     *
     * @return list<string>
     */
    public static function decisionTargets(): array
    {
        return [
            ApplicationStatus::UNDER_REVIEW->value,
            ApplicationStatus::APPROVED->value,
            ApplicationStatus::REJECTED->value,
            ApplicationStatus::SUSPENDED->value,
        ];
    }

    private function __construct()
    {
        // Static state map only; not instantiable.
    }
}
