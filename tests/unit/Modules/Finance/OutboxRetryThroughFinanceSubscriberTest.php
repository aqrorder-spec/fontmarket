<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Common\Events\EventDispatcher;
use Common\Time\Clock;
use DateTimeImmutable;
use Modules\Finance\Application\Events\SettlementSubscriber;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Domain\Enums\OutboxStatus;
use RuntimeException;
use Tests\Support\Notification\InMemoryOutboxEventRepository;
use Tests\Support\TestCase;

/**
 * FIN-CP02/F02 — the end-state over the REAL drain machinery: an
 * order.paid row whose settlement execution FAILS is retried with
 * bounded backoff (NOT marked processed — the pre-remediation lie),
 * and once the failure clears the row drains to processed exactly
 * once per attempt, settling exactly once in total (idempotent
 * command).
 *
 * @covers \Modules\Finance\Application\Events\SettlementSubscriber
 */
final class OutboxRetryThroughFinanceSubscriberTest extends TestCase
{
    public function testAFailedSettlementRowRetriesWithBackoffThenDrainsAfterRecovery(): void
    {
        $settlement        = new SettlementDouble();
        $settlement->failWith = new RuntimeException('settlement exploded: order #42');

        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe('order.paid', new SettlementSubscriber(static fn (): object => $settlement));

        $events = new InMemoryOutboxEventRepository();
        $rowId  = $events->insert(new OutboxEvent(
            id: null,
            eventId: 'OE-f02-1',
            eventName: 'order.paid',
            aggregateId: '42',
            occurredAt: '2026-12-25 12:00:00',
            sourceModule: 'order',
            schemaVersion: 1,
            payload: ['order_id' => 42],
            status: OutboxStatus::Pending,
            attempts: 0,
        ));

        $clock     = new AdvancingClock('2026-12-25 12:00:00');
        $processor = new OutboxProcessor($events, $dispatcher, $clock);

        // (1) The failing settlement: the row must NOT be processed.
        $published = $processor->process(10);

        self::assertSame(0, $published, 'a failed settlement publishes nothing.');

        $row = $events->findById($rowId);

        self::assertNotNull($row);
        self::assertSame(OutboxStatus::Pending, $row->status, 'F02: the failed row stays pending for the bounded retry — never a silent processed lie.');
        self::assertSame(1, $row->attempts);
        self::assertSame('2026-12-25 12:00:02', $row->nextAttemptAt, 'backoff = base 2^1 seconds.');
        self::assertSame('settlement exploded: order #42', $row->lastError, 'the failure message is carried on the row.');

        // (2) Before the backoff elapses the row is not due — no retry burn.
        $clock->advance('+1 second');
        self::assertSame(0, $processor->process(10), 'the row is not due before the backoff elapses.');
        self::assertSame([42], $settlement->handled, 'exactly one execution attempt so far.');

        // (3) After the backoff the row is due; the failure has cleared;
        // the settlement replays IDEMPOTENTLY and the row drains.
        $clock->advance('+1 second');
        $settlement->failWith = null;

        $published = $processor->process(10);

        self::assertSame(1, $published, 'the recovered row publishes.');

        $row = $events->findById($rowId);

        self::assertNotNull($row);
        self::assertSame(OutboxStatus::Processed, $row->status, 'the row reaches the honest terminal state only after a successful execution.');
        self::assertSame([42, 42], $settlement->handled, 'two execution attempts (failed + retried), never a third.');
    }

    public function testAPersistentlyFailingSettlementRowGoesTerminalFailedWithTheLastError(): void
    {
        $settlement     = new SettlementDouble();
        $settlement->failWith = new RuntimeException('settlement permanently broken');

        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe('order.paid', new SettlementSubscriber(static fn (): object => $settlement));

        $events = new InMemoryOutboxEventRepository();
        $rowId  = $events->insert(new OutboxEvent(
            id: null,
            eventId: 'OE-f02-2',
            eventName: 'order.paid',
            aggregateId: '43',
            occurredAt: '2026-12-25 12:00:00',
            sourceModule: 'order',
            schemaVersion: 1,
            payload: ['order_id' => 43],
            status: OutboxStatus::Pending,
            attempts: 4,
        ));

        $clock     = new AdvancingClock('2026-12-25 12:00:00');
        $processor = new OutboxProcessor($events, $dispatcher, $clock);

        // attempts=4 + this failure = 5 = OUTBOX_MAX_ATTEMPTS: terminal.
        $clock->advance('+30 seconds');
        $published = $processor->process(10);

        self::assertSame(0, $published);

        $row = $events->findById($rowId);

        self::assertNotNull($row);
        self::assertSame(OutboxStatus::Failed, $row->status, 'after the attempts budget the row is terminal failed — visible, with last_error, replayable via finance:replay-settlement.');
        self::assertSame(5, $row->attempts);
        self::assertSame('settlement permanently broken', $row->lastError);
    }
}

/**
 * Duck-typed RecordOrderSettlement double: throws while failWith is set,
 * answers 1 otherwise (one creator settled).
 */
final class SettlementDouble
{
    public ?RuntimeException $failWith = null;

    /** @var list<int> */
    public array $handled = [];

    public function handle(int $orderId): int
    {
        $this->handled[] = $orderId;

        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        return 1;
    }
}

/**
 * Deterministic clock with a manual advance() so backoff windows can
 * elapse inside a single test (the frozen Notification FixedClock has
 * no advance seam).
 */
final class AdvancingClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $now)
    {
        $this->now = new DateTimeImmutable($now, new \DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function nowString(): string
    {
        return $this->now->format('Y-m-d H:i:s');
    }

    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
