<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Common\State\InvalidTransitionException;
use Modules\Finance\Domain\Enums\PayoutRequestStatus;
use Modules\Finance\Domain\Enums\PayoutTransactionStatus;
use Modules\Finance\Domain\Enums\ReconciliationItemStatus;
use Tests\Support\TestCase;

/**
 * Payout state machines (FIN-004/005/006; invariant 13): every legal
 * transition passes TransitionGuard; illegal or self transitions throw;
 * terminal states have no outgoing edges.
 *
 * @covers FIN-004 FIN-005 FIN-006
 */
final class PayoutMachineTest extends TestCase
{
    public function testPayoutRequestLegalTransitionsPass(): void
    {
        PayoutRequestStatus::assertTransition('requested', 'approved');
        PayoutRequestStatus::assertTransition('requested', 'rejected');
        PayoutRequestStatus::assertTransition('approved', 'processed');
        PayoutRequestStatus::assertTransition('approved', 'failed');

        self::assertTrue(PayoutRequestStatus::canTransition('requested', 'approved'));
        self::assertTrue(PayoutRequestStatus::canTransition('approved', 'processed'));
        self::assertTrue(PayoutRequestStatus::canTransition('approved', 'failed'));
    }

    public function testPayoutRequestIllegalTransitionsThrow(): void
    {
        $this->expectException(InvalidTransitionException::class);
        PayoutRequestStatus::assertTransition('requested', 'processed');
    }

    public function testPayoutRequestTerminalStatesAreFrozen(): void
    {
        foreach (['processed', 'rejected', 'failed'] as $terminal) {
            self::assertFalse(PayoutRequestStatus::canTransition($terminal, 'approved'), "{$terminal} must be terminal.");
            self::assertFalse(PayoutRequestStatus::canTransition($terminal, 'processed'), "{$terminal} must be terminal.");
        }
    }

    public function testPayoutRequestSelfTransitionThrows(): void
    {
        $this->expectException(InvalidTransitionException::class);
        PayoutRequestStatus::assertTransition('requested', 'requested');
    }

    public function testPayoutTransactionMachine(): void
    {
        self::assertTrue(PayoutTransactionStatus::canTransition('sent', 'confirmed'));
        self::assertTrue(PayoutTransactionStatus::canTransition('sent', 'failed'));
        self::assertFalse(PayoutTransactionStatus::canTransition('confirmed', 'sent'));
        self::assertFalse(PayoutTransactionStatus::canTransition('failed', 'confirmed'));

        $this->expectException(InvalidTransitionException::class);
        PayoutTransactionStatus::assertTransition('confirmed', 'failed');
    }

    public function testReconciliationItemMachine(): void
    {
        self::assertTrue(ReconciliationItemStatus::canTransition('pending', 'matched'));
        self::assertTrue(ReconciliationItemStatus::canTransition('pending', 'mismatched'));
        self::assertFalse(ReconciliationItemStatus::canTransition('matched', 'pending'));
        self::assertFalse(ReconciliationItemStatus::canTransition('mismatched', 'matched'));

        $this->expectException(InvalidTransitionException::class);
        ReconciliationItemStatus::assertTransition('matched', 'mismatched');
    }

    public function testMapCoversEveryStatusValue(): void
    {
        self::assertSame(
            array_values(PayoutRequestStatus::values()),
            array_keys(PayoutRequestStatus::MAP),
            'Every payout request status has a MAP entry (terminal = []).',
        );
        self::assertSame(
            array_values(PayoutTransactionStatus::values()),
            array_keys(PayoutTransactionStatus::MAP),
        );
        self::assertSame(
            array_values(ReconciliationItemStatus::values()),
            array_keys(ReconciliationItemStatus::MAP),
        );
    }
}
