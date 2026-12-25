<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Closure;
use Common\Events\EventDispatcher;
use Modules\Finance\Application\Events\SettlementSubscriber;
use RuntimeException;
use Tests\Support\Analytics\StubDomainEvent;
use Tests\Support\TestCase;

/**
 * FIN-CP02/F02 — the settlement subscriber's failure semantics:
 * a malformed event is DROPPED (not retried); a command failure
 * PROPAGATES (the outbox drain's bounded retry governs it — the
 * swallow that silently marked failed settlements 'processed' is
 * gone); the happy path resolves the command lazily per dispatch.
 *
 * @covers \Modules\Finance\Application\Events\SettlementSubscriber
 */
final class SettlementSubscriberTest extends TestCase
{
    /**
     * @return array{0: SettlementSpy, 1: EventDispatcher}
     */
    private function bridge(): array
    {
        $spy        = new SettlementSpy();
        $factory    = self::countingFactory($spy);
        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe('order.paid', new SettlementSubscriber($factory));

        return [$spy, $dispatcher];
    }

    /** @return Closure(): object */
    private static function countingFactory(SettlementSpy $spy): Closure
    {
        return static function () use ($spy): object {
            ++$spy->resolutions;

            return $spy;
        };
    }

    public function testHappyPathResolvesTheCommandLazilyAndSettles(): void
    {
        [$spy, $dispatcher] = $this->bridge();

        $dispatcher->dispatch(new StubDomainEvent('order.paid', ['order_id' => 42]));

        self::assertSame([42], $spy->handled, 'the settlement command handled the parsed order id exactly once.');
        self::assertSame(1, $spy->resolutions, 'the factory resolved the command once (lazy per dispatch).');
    }

    public function testMalformedEventWithoutAnOrderIdIsDroppedNotRetried(): void
    {
        [$spy, $dispatcher] = $this->bridge();

        $dispatcher->dispatch(new StubDomainEvent('order.paid', ['buyer_id' => 7]));
        $dispatcher->dispatch(new StubDomainEvent('order.paid', []));
        $dispatcher->dispatch(new StubDomainEvent('order.paid', ['order_id' => 0]));

        self::assertSame([], $spy->handled, 'a malformed order.paid payload never reaches the command.');
        self::assertSame(0, $spy->resolutions, 'the factory is never resolved for a dropped event.');
    }

    public function testASettlementFailurePropagatesToTheDrain(): void
    {
        $spy = new SettlementSpy();

        $spy->failWith = new RuntimeException('ledger append failed');

        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe('order.paid', new SettlementSubscriber(static fn (): object => $spy));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ledger append failed');

        $dispatcher->dispatch(new StubDomainEvent('order.paid', ['order_id' => 42]));
    }
}

/**
 * Duck-typed RecordOrderSettlement double (the subscriber seam is
 * factory-injected precisely so failures can be staged).
 */
final class SettlementSpy
{
    public ?RuntimeException $failWith = null;

    /** @var list<int> */
    public array $handled = [];

    public int $resolutions = 0;

    public function handle(int $orderId): int
    {
        $this->handled[] = $orderId;

        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        return 1;
    }
}
