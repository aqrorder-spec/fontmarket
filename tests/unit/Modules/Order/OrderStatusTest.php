<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Order;

use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Order\Domain\Enums\OrderStatus;
use Tests\Support\TestCase;

/**
 * Order status machine (PAY-001; PRD §6.6): the full transition matrix —
 * every legal edge passes TransitionGuard, every illegal edge throws; the
 * MAP covers exactly the enum cases (drift lock); terminal states accept
 * no outgoing edge.
 *
 * @covers PAY-001
 * @covers CHK-003 (status immutability through the machine only)
 */
final class OrderStatusTest extends TestCase
{
    public function testMapCoversEveryCaseExactly(): void
    {
        self::assertSame(
            OrderStatus::caseValues(),
            array_keys(OrderStatus::MAP),
            'MAP keys must mirror the enum cases with no drift.',
        );
    }

    /**
     * Full legal/illegal matrix: for every (from, to) pair the guard
     * matches the MAP bucket exactly.
     */
    public function testFullTransitionMatrixMatchesTheMap(): void
    {
        $cases = OrderStatus::caseValues();

        foreach ($cases as $from) {
            foreach ($cases as $to) {
                $legal     = in_array($to, OrderStatus::MAP[$from], true);
                $isSameRow = $from === $to;

                try {
                    TransitionGuard::assert($from, $to, OrderStatus::MAP, 'order matrix');
                    $asserted = true;
                } catch (InvalidTransitionException) {
                    $asserted = false;
                }

                self::assertSame(
                    $legal && ! $isSameRow,
                    $asserted,
                    sprintf('Guard verdict for %s -> %s does not match the MAP bucket.', $from, $to),
                );
            }
        }
    }

    public function testPendingPaymentEdges(): void
    {
        self::assertSame(
            ['paid', 'expired', 'cancelled', 'payment_failed'],
            OrderStatus::MAP['pending_payment'],
            'pending_payment opens exactly the four payment-window edges.',
        );
    }

    public function testPaidEdges(): void
    {
        self::assertSame(
            ['fulfilled', 'completed', 'partially_refunded', 'refunded', 'disputed'],
            OrderStatus::MAP['paid'],
            'paid opens exactly the five post-payment edges.',
        );
    }

    public function testFulfilledOnlyCompletes(): void
    {
        self::assertSame(['completed'], OrderStatus::MAP['fulfilled']);
    }

    public function testPartiallyRefundedOnlyCompletesTheRefund(): void
    {
        self::assertSame(['refunded'], OrderStatus::MAP['partially_refunded']);
    }

    public function testTerminalStatesHaveNoOutgoingEdges(): void
    {
        foreach (OrderStatus::cases() as $case) {
            if ($case->isTerminal()) {
                self::assertSame([], OrderStatus::MAP[$case->value], sprintf('%s must be terminal.', $case->value));
            }
        }

        self::assertSame(
            ['refunded', 'completed', 'expired', 'cancelled', 'payment_failed', 'disputed'],
            array_values(array_map(
                static fn (OrderStatus $case): string => $case->value,
                array_filter(OrderStatus::cases(), static fn (OrderStatus $case): bool => $case->isTerminal()),
            )),
            'Exactly the six documented terminal states are terminal.',
        );
    }

    public function testCanTransitionHelperMatchesTheGuard(): void
    {
        self::assertTrue(TransitionGuard::canTransition('pending_payment', 'paid', OrderStatus::MAP));
        self::assertTrue(TransitionGuard::canTransition('paid', 'fulfilled', OrderStatus::MAP));
        self::assertTrue(TransitionGuard::canTransition('paid', 'refunded', OrderStatus::MAP));
        self::assertTrue(TransitionGuard::canTransition('partially_refunded', 'refunded', OrderStatus::MAP));
        self::assertTrue(TransitionGuard::canTransition('fulfilled', 'completed', OrderStatus::MAP));
        self::assertFalse(TransitionGuard::canTransition('completed', 'paid', OrderStatus::MAP));
        self::assertFalse(TransitionGuard::canTransition('cancelled', 'paid', OrderStatus::MAP));
        self::assertFalse(TransitionGuard::canTransition('expired', 'paid', OrderStatus::MAP));
        self::assertFalse(TransitionGuard::canTransition('refunded', 'paid', OrderStatus::MAP));
        self::assertFalse(TransitionGuard::canTransition('payment_failed', 'paid', OrderStatus::MAP));
        self::assertFalse(TransitionGuard::canTransition('disputed', 'refunded', OrderStatus::MAP));
    }

    public function testAwaitsPaymentScopeIsPendingOnly(): void
    {
        self::assertTrue(OrderStatus::PENDING_PAYMENT->awaitsPayment());
        self::assertFalse(OrderStatus::PAID->awaitsPayment());
        self::assertFalse(OrderStatus::CANCELLED->awaitsPayment());
    }

    public function testFulfillmentScopeIsPaidThroughCompleted(): void
    {
        self::assertTrue(OrderStatus::PAID->isFulfillmentScope());
        self::assertTrue(OrderStatus::FULFILLED->isFulfillmentScope());
        self::assertTrue(OrderStatus::COMPLETED->isFulfillmentScope());
        self::assertFalse(OrderStatus::PENDING_PAYMENT->isFulfillmentScope());
        self::assertFalse(OrderStatus::REFUNDED->isFulfillmentScope());
    }
}
