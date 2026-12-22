<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Engagement;

use Modules\Engagement\Domain\Enums\ReviewStatus;
use Tests\Support\TestCase;

/**
 * ReviewStatus machine drift lock (ADR-0026 §5): the TransitionGuard
 * MAP keys/values must exactly match the enum cases, and the visibility
 * / edit-window predicates must mirror the pre-moderation policy.
 *
 * @covers ENG-001
 */
final class ReviewStatusTest extends TestCase
{
    public function testMapCoversEveryCaseExactlyOnce(): void
    {
        $cases = ReviewStatus::caseValues();
        $map   = ReviewStatus::MAP;

        sort($cases);
        $keys = array_keys($map);
        sort($keys);

        self::assertSame($cases, $keys, 'MAP keys must be exactly the enum case values.');

        $mappedTargets = [];

        foreach ($map as $targets) {
            foreach ($targets as $target) {
                $mappedTargets[] = $target;
            }
        }

        foreach ($mappedTargets as $target) {
            self::assertContains($target, $cases, sprintf('MAP target "%s" is not an enum case.', $target));
        }
    }

    public function testOnlyApprovedIsPubliclyVisible(): void
    {
        self::assertTrue(ReviewStatus::APPROVED->isPubliclyVisible());
        self::assertFalse(ReviewStatus::PENDING->isPubliclyVisible());
        self::assertFalse(ReviewStatus::REJECTED->isPubliclyVisible());
        self::assertFalse(ReviewStatus::SUSPENDED->isPubliclyVisible());
    }

    public function testOnlyPendingIsOwnerEditable(): void
    {
        self::assertTrue(ReviewStatus::PENDING->isOwnerEditable());
        self::assertFalse(ReviewStatus::APPROVED->isOwnerEditable());
        self::assertFalse(ReviewStatus::REJECTED->isOwnerEditable());
        self::assertFalse(ReviewStatus::SUSPENDED->isOwnerEditable());
    }

    public function testApprovedReviewCanBeSuspendedAndReinstated(): void
    {
        $map = ReviewStatus::MAP;

        self::assertContains('suspended', $map['approved']);
        self::assertContains('approved', $map['suspended']);
    }

    public function testRejectedIsTerminal(): void
    {
        self::assertSame([], ReviewStatus::MAP['rejected']);
    }
}
