<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Domain\Enums\RefundStatus;
use Tests\Support\TestCase;

/**
 * Payment-side status machine coverage (PRD §6.6: payment statuses are
 * a SEPARATE machine from order statuses): allowed edges pass, illegal
 * edges throw through TransitionGuard, terminal states accept nothing,
 * and the MAP buckets stay in lockstep with the enum cases (drift
 * guard).
 *
 * @covers PAY-001 PAY-003 PAY-007
 */
final class PaymentMachineTest extends TestCase
{
    // ----------------------------------------------------------------
    // PaymentAttemptStatus
    // ----------------------------------------------------------------

    public function testAttemptMachineAllowsTheDocumentedEdges(): void
    {
        $allowed = [
            ['initiated', 'redirected'],
            ['initiated', 'succeeded'],
            ['initiated', 'failed'],
            ['initiated', 'expired'],
            ['initiated', 'cancelled'],
            ['redirected', 'succeeded'],
            ['redirected', 'failed'],
            ['redirected', 'expired'],
            ['redirected', 'cancelled'],
        ];

        foreach ($allowed as [$from, $to]) {
            TransitionGuard::assert($from, $to, PaymentAttemptStatus::MAP, 'test');
            $this->assertTrue(TransitionGuard::canTransition($from, $to, PaymentAttemptStatus::MAP), $from . ' -> ' . $to);
        }
    }

    public function testAttemptTerminalStatesAcceptNothing(): void
    {
        foreach (['succeeded', 'failed', 'expired', 'cancelled'] as $terminal) {
            $this->assertSame([], PaymentAttemptStatus::MAP[$terminal]);
            $this->assertTrue(PaymentAttemptStatus::from($terminal)->isTerminal());

            $this->expectException(InvalidTransitionException::class);

            TransitionGuard::assert($terminal, 'initiated', PaymentAttemptStatus::MAP, 'test');
        }
    }

    public function testAttemptMapCoversExactlyTheEnumCases(): void
    {
        $cases = PaymentAttemptStatus::caseValues();
        sort($cases);
        $mapKeys = array_keys(PaymentAttemptStatus::MAP);
        sort($mapKeys);

        $this->assertSame($cases, $mapKeys, 'MAP keys must stay in lockstep with the enum cases.');

        $values = array_merge(...array_values(PaymentAttemptStatus::MAP));

        $this->assertSame(
            [],
            array_values(array_diff($values, $cases)),
            'Every MAP target must be a valid case value.',
        );
    }

    public function testAttemptStatusesAreSeparateFromOrderStatusVocabulary(): void
    {
        // PRD §6.6: the machines are separate; the order vocabulary
        // ('paid', 'pending_payment', ...) must never appear here.
        $orderVocabulary = ['paid', 'pending_payment', 'fulfilled', 'completed', 'partially_refunded', 'refunded', 'disputed', 'expired'];

        // 'expired' legitimately exists in BOTH machines; everything else
        // from the order vocabulary must be absent from the attempt cases.
        $overlap = array_intersect($orderVocabulary, PaymentAttemptStatus::caseValues());

        $this->assertSame(['expired'], array_values($overlap));
    }

    // ----------------------------------------------------------------
    // PaymentTransactionStatus
    // ----------------------------------------------------------------

    public function testTransactionMachineAllowsPendingToVerifiedAndFailedOnly(): void
    {
        $this->assertTrue(TransitionGuard::canTransition('pending', 'verified', PaymentTransactionStatus::MAP));
        $this->assertTrue(TransitionGuard::canTransition('pending', 'failed', PaymentTransactionStatus::MAP));

        $this->expectException(InvalidTransitionException::class);

        TransitionGuard::assert('verified', 'failed', PaymentTransactionStatus::MAP, 'test');
    }

    public function testTransactionTerminalStatesAcceptNothing(): void
    {
        $this->assertTrue(PaymentTransactionStatus::VERIFIED->isTerminal());
        $this->assertTrue(PaymentTransactionStatus::FAILED->isTerminal());
        $this->assertSame([], PaymentTransactionStatus::MAP['verified']);
        $this->assertSame([], PaymentTransactionStatus::MAP['failed']);

        $this->expectException(InvalidTransitionException::class);

        TransitionGuard::assert('failed', 'pending', PaymentTransactionStatus::MAP, 'test');
    }

    public function testTransactionMapMatchesEnumCases(): void
    {
        $cases = PaymentTransactionStatus::caseValues();
        sort($cases);
        $mapKeys = array_keys(PaymentTransactionStatus::MAP);
        sort($mapKeys);

        $this->assertSame($cases, $mapKeys);
    }

    // ----------------------------------------------------------------
    // RefundStatus
    // ----------------------------------------------------------------

    public function testRefundMachineAllowsTheDocumentedEdges(): void
    {
        $allowed = [
            ['requested', 'approved'],
            ['requested', 'processed'],
            ['requested', 'rejected'],
            ['approved', 'processed'],
            ['approved', 'rejected'],
        ];

        foreach ($allowed as [$from, $to]) {
            $this->assertTrue(TransitionGuard::canTransition($from, $to, RefundStatus::MAP), $from . ' -> ' . $to);
        }
    }

    public function testRefundMachineRejectsBackwardEdges(): void
    {
        $this->expectException(InvalidTransitionException::class);

        TransitionGuard::assert('processed', 'requested', RefundStatus::MAP, 'test');
    }

    public function testRefundTerminalStatesAcceptNothing(): void
    {
        $this->assertTrue(RefundStatus::PROCESSED->isTerminal());
        $this->assertTrue(RefundStatus::REJECTED->isTerminal());

        $this->expectException(InvalidTransitionException::class);

        TransitionGuard::assert('rejected', 'approved', RefundStatus::MAP, 'test');
    }

    public function testRefundMapMatchesEnumCases(): void
    {
        $cases = RefundStatus::caseValues();
        sort($cases);
        $mapKeys = array_keys(RefundStatus::MAP);
        sort($mapKeys);

        $this->assertSame($cases, $mapKeys);
    }
}
