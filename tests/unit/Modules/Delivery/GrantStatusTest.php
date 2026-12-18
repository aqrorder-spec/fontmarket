<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Delivery;

use Common\State\TransitionGuard;
use Modules\Delivery\Domain\Enums\GrantStatus;
use Tests\Support\TestCase;

/**
 * Grant lifecycle map (STR-008; PRD §6.3 note — TransitionGuard-driven):
 * `issued` transitions to redeemed/expired/revoked; redeemed/expired/
 * revoked are terminal (no further transition, including self).
 *
 * @covers STR-008
 */
final class GrantStatusTest extends TestCase
{
    public function testIssuedCanTransitionToEveryTerminalState(): void
    {
        foreach ([GrantStatus::REDEEMED, GrantStatus::EXPIRED, GrantStatus::REVOKED] as $to) {
            TransitionGuard::assert('issued', $to->value, GrantStatus::MAP, sprintf('grant test %s', $to->value));
            $this->addToAssertionCount(1);
        }

        self::assertTrue(GrantStatus::ISSUED->canBecome(GrantStatus::REDEEMED));
        self::assertTrue(GrantStatus::ISSUED->canBecome(GrantStatus::EXPIRED));
        self::assertTrue(GrantStatus::ISSUED->canBecome(GrantStatus::REVOKED));
    }

    public function testTerminalStatesRejectEveryFurtherTransition(): void
    {
        $all = GrantStatus::cases();

        foreach ([GrantStatus::REDEEMED, GrantStatus::EXPIRED, GrantStatus::REVOKED] as $terminal) {
            foreach ($all as $to) {
                self::assertFalse(
                    $terminal->canBecome($to),
                    sprintf('%s must be terminal (no %s transition).', $terminal->value, $to->value),
                );
            }
        }
    }

    public function testIssuedCannotSelfTransition(): void
    {
        self::assertFalse(GrantStatus::ISSUED->canBecome(GrantStatus::ISSUED));
    }

    public function testCaseValuesListEveryBackingValue(): void
    {
        self::assertSame(
            ['issued', 'redeemed', 'expired', 'revoked'],
            GrantStatus::caseValues(),
        );
    }

    public function testMapMatrixMatchesTheDomainRule(): void
    {
        self::assertSame(['redeemed', 'expired', 'revoked'], GrantStatus::MAP['issued']);
        self::assertSame([], GrantStatus::MAP['redeemed']);
        self::assertSame([], GrantStatus::MAP['expired']);
        self::assertSame([], GrantStatus::MAP['revoked']);
        self::assertSame(array_keys(GrantStatus::MAP), GrantStatus::caseValues(), 'Every case has a MAP entry.');
    }
}
