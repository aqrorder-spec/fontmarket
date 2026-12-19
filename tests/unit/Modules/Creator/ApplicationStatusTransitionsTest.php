<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Creator;

use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Domain\State\ApplicationTransitions;
use Tests\Support\TestCase;

/**
 * Creator application status machine (CRT-001; PRD §6.3 note:
 * transitions validated via TransitionGuard with an explicit allowed-map).
 *
 * @covers CRT-001
 * @covers CRT-003
 */
final class ApplicationStatusTransitionsTest extends TestCase
{
    public function testAllowedMapCoversEveryEnumCaseExactly(): void
    {
        $map = ApplicationTransitions::MAP;

        self::assertSame(
            array_values(array_map(static fn (ApplicationStatus $case): string => $case->value, ApplicationStatus::cases())),
            array_keys($map),
            'Every ApplicationStatus case must have exactly one allowed-map entry (drift guard).',
        );

        foreach ($map as $targets) {
            foreach ($targets as $target) {
                self::assertContains($target, ApplicationStatus::caseValues());
            }
        }
    }

    public function testSubmittedMovesToUnderReviewOnly(): void
    {
        TransitionGuard::assert('submitted', 'under_review', ApplicationTransitions::MAP, 'test');

        $this->expectException(InvalidTransitionException::class);
        TransitionGuard::assert('submitted', 'approved', ApplicationTransitions::MAP, 'test');
    }

    public function testSubmittedCannotBeRejectedDirectly(): void
    {
        $this->expectException(InvalidTransitionException::class);
        TransitionGuard::assert('submitted', 'rejected', ApplicationTransitions::MAP, 'test');
    }

    public function testUnderReviewCanApproveOrReject(): void
    {
        $this->expectNotToPerformAssertions();

        TransitionGuard::assert('under_review', 'approved', ApplicationTransitions::MAP, 'test');
        TransitionGuard::assert('under_review', 'rejected', ApplicationTransitions::MAP, 'test');
    }

    public function testUnderReviewCannotSuspend(): void
    {
        $this->expectException(InvalidTransitionException::class);
        TransitionGuard::assert('under_review', 'suspended', ApplicationTransitions::MAP, 'test');
    }

    public function testApprovedCanSuspendOnly(): void
    {
        TransitionGuard::assert('approved', 'suspended', ApplicationTransitions::MAP, 'test');

        foreach (['rejected', 'under_review', 'submitted'] as $target) {
            self::assertFalse(
                TransitionGuard::canTransition('approved', $target, ApplicationTransitions::MAP),
                sprintf('approved -> %s must not be reachable (needs a new review round).', $target),
            );
        }
    }

    public function testRejectedAndSuspendedAreTerminal(): void
    {
        foreach (['rejected', 'suspended'] as $terminal) {
            foreach (ApplicationStatus::caseValues() as $target) {
                if ($target === $terminal) {
                    continue;
                }

                self::assertFalse(
                    TransitionGuard::canTransition($terminal, $target, ApplicationTransitions::MAP),
                    sprintf('%s -> %s must be blocked (terminal state).', $terminal, $target),
                );
            }

            $status = ApplicationStatus::from($terminal);
            self::assertTrue($status->isTerminal());
            self::assertFalse($status->grantsCreatorRights());
        }

        self::assertTrue(ApplicationStatus::APPROVED->grantsCreatorRights());
        self::assertFalse(ApplicationStatus::APPROVED->isTerminal());
    }

    public function testSelfTransitionIsAlwaysRejected(): void
    {
        foreach (ApplicationStatus::caseValues() as $status) {
            self::assertFalse(
                TransitionGuard::canTransition($status, $status, ApplicationTransitions::MAP),
                sprintf('%s -> %s self-transition must be blocked.', $status, $status),
            );
        }
    }

    public function testDecisionTargetsExposeTheAdminDecisionSurface(): void
    {
        self::assertSame(
            ['under_review', 'approved', 'rejected', 'suspended'],
            ApplicationTransitions::decisionTargets(),
        );
    }

    public function testAssertValidCaseAcceptsMachineStatesAndRejectsUnknown(): void
    {
        foreach (ApplicationStatus::caseValues() as $value) {
            TransitionGuard::assertValidCase($value, ApplicationStatus::caseValues());
        }

        $this->expectException(\InvalidArgumentException::class);
        TransitionGuard::assertValidCase('draft', ApplicationStatus::caseValues());
    }
}
