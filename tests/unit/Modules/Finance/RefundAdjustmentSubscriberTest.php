<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Closure;
use Common\Events\EventDispatcher;
use Modules\Finance\Application\Events\RefundAdjustmentSubscriber;
use RuntimeException;
use Tests\Support\Analytics\StubDomainEvent;
use Tests\Support\TestCase;

/**
 * FIN-CP02/F02 — the refund-adjustment subscriber's failure semantics:
 * a complete payload reaches the command parsed; an incomplete payload
 * is DROPPED (not retried — retrying cannot fix the producer); a
 * command failure PROPAGATES to the drain's bounded retry (the swallow
 * is gone). HELD outcomes are return-0 decisions inside the command —
 * they never throw and are not retried (the command's own contract).
 *
 * @covers \Modules\Finance\Application\Events\RefundAdjustmentSubscriber
 */
final class RefundAdjustmentSubscriberTest extends TestCase
{
    private const COMPLETE_PAYLOAD = [
        'refund_ref'   => 'RF-TEST-1',
        'order_id'     => 42,
        'amount_minor' => 1500,
        'currency'     => 'IDR',
    ];

    /**
     * @return array{0: RefundAdjustmentSpy, 1: EventDispatcher}
     */
    private function bridge(): array
    {
        $spy        = new RefundAdjustmentSpy();
        $factory    = self::countingFactory($spy);
        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe('finance.refund_processed', new RefundAdjustmentSubscriber($factory));

        return [$spy, $dispatcher];
    }

    /** @return Closure(): object */
    private static function countingFactory(RefundAdjustmentSpy $spy): Closure
    {
        return static function () use ($spy): object {
            ++$spy->resolutions;

            return $spy;
        };
    }

    public function testCompletePayloadReachesTheCommandParsed(): void
    {
        [$spy, $dispatcher] = $this->bridge();

        $dispatcher->dispatch(new StubDomainEvent('finance.refund_processed', self::COMPLETE_PAYLOAD));

        self::assertSame(
            [['RF-TEST-1', 42, 1500, 'IDR']],
            $spy->handled,
            'the refund adjustment command received the parsed payload exactly once.',
        );
        self::assertSame(1, $spy->resolutions);
    }

    /**
     * @return array<string, list<array<string, int|string>>>
     */
    public static function incompletePayloadProvider(): array
    {
        $complete = self::COMPLETE_PAYLOAD;

        return [
            'no refund_ref'  => [['refund_ref' => '', 'order_id' => 42, 'amount_minor' => 1500, 'currency' => 'IDR']],
            'no order_id'    => [array_merge($complete, ['order_id' => 0])],
            'no amount'      => [array_merge($complete, ['amount_minor' => 0])],
            'no currency'    => [array_merge($complete, ['currency' => ''])],
            'empty payload'  => [[]],
        ];
    }

    /**
     * @dataProvider incompletePayloadProvider
     *
     * @param array<string, int|string> $payload
     */
    public function testIncompletePayloadIsDroppedNotRetried(array $payload): void
    {
        [$spy, $dispatcher] = $this->bridge();

        $dispatcher->dispatch(new StubDomainEvent('finance.refund_processed', $payload));

        self::assertSame([], $spy->handled, 'an incomplete refund event never reaches the command.');
        self::assertSame(0, $spy->resolutions, 'the factory is never resolved for a dropped event.');
    }

    public function testAnAdjustmentFailurePropagatesToTheDrain(): void
    {
        $spy = new RefundAdjustmentSpy();

        $spy->failWith = new RuntimeException('adjustment anchor poisoned');

        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe('finance.refund_processed', new RefundAdjustmentSubscriber(static fn (): object => $spy));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('adjustment anchor poisoned');

        $dispatcher->dispatch(new StubDomainEvent('finance.refund_processed', self::COMPLETE_PAYLOAD));
    }
}

/**
 * Duck-typed RecordRefundAdjustment double.
 */
final class RefundAdjustmentSpy
{
    public ?RuntimeException $failWith = null;

    /** @var list<array{0: string, 1: int, 2: int, 3: string}> */
    public array $handled = [];

    public int $resolutions = 0;

    public function handle(string $refundRef, int $orderId, int $amountMinor, string $currency): int
    {
        $this->handled[] = [$refundRef, $orderId, $amountMinor, $currency];

        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        return 1;
    }
}
