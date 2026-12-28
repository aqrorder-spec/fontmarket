<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Analytics;

use Modules\Analytics\Application\Recorder\AnalyticsRecorder;
use Modules\Analytics\Application\Recorder\DomainEventRecorder;
use Modules\Notification\Application\ReplayedDomainEvent;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Tests\Support\Analytics\InMemoryAnalyticsEventRepository;
use Tests\Support\Analytics\StubDomainEvent;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ANA-01, 2026-12-28): the analytics sink
 * had NO idempotency key. The outbox delivers at least once (dispatch then
 * mark in two steps; a later subscriber's failure retries the row), the
 * wildcard recorder runs FIRST, and every retry appended the fact again —
 * PROVEN on the real engine at the audit (one event, three rows).
 *
 * The replay carrier's outbox event id is the fact's identity: it must
 * travel into the row, and one id must mean one fact. A live event without
 * an id (the kernel default) is still recorded — the direct-recorded names
 * carry none.
 *
 * @covers PM4-ANA-01
 */
final class RedeliveryIdempotencyTest extends TestCase
{
    public function testAReplayedDomainEventCarriesItsOutboxEventIdIntoTheRow(): void
    {
        $repository = new InMemoryAnalyticsEventRepository();
        $recorder   = new DomainEventRecorder(new AnalyticsRecorder($repository));

        $recorder->recordDomainEvent(ReplayedDomainEvent::fromOutboxEvent(self::outboxRow('OE-unit-anchor-1')));

        self::assertSame(1, $repository->eventCount());
        self::assertSame('OE-unit-anchor-1', $repository->events()[0]->eventId, 'The outbox event id is the analytics fact identity.');
        self::assertSame('payment.succeeded', $repository->events()[0]->eventName);
        self::assertSame(42, $repository->events()[0]->actorId);
    }

    public function testTheSameEventIdDeliveredTwiceIsOneFact(): void
    {
        $repository = new InMemoryAnalyticsEventRepository();
        $recorder   = new DomainEventRecorder(new AnalyticsRecorder($repository));

        // Two drains of one outbox row (the crash-recovery replay, or the
        // retry after a later named subscriber failed) hand the sink the
        // SAME event id twice.
        $recorder->recordDomainEvent(ReplayedDomainEvent::fromOutboxEvent(self::outboxRow('OE-unit-anchor-2')));
        $recorder->recordDomainEvent(ReplayedDomainEvent::fromOutboxEvent(self::outboxRow('OE-unit-anchor-2')));

        self::assertSame(1, $repository->eventCount(), 'A redelivered event is the outbox contract — never a second fact.');
    }

    public function testALiveEventWithoutAnIdIsStillRecorded(): void
    {
        $repository = new InMemoryAnalyticsEventRepository();
        $recorder   = new DomainEventRecorder(new AnalyticsRecorder($repository));

        $recorder->recordDomainEvent(new StubDomainEvent('catalog.product_published', ['product_id' => 7]));

        self::assertSame(1, $repository->eventCount());
        self::assertNull($repository->events()[0]->eventId, 'A live event carries no outbox id — recorded, never deduplicated.');
    }

    private static function outboxRow(string $eventId): OutboxEvent
    {
        return new OutboxEvent(
            null,
            $eventId,
            'payment.succeeded',
            '1',
            '2026-12-28 12:00:00',
            'Payment',
            1,
            ['buyer_id' => 42, 'amount_minor' => 50000],
        );
    }
}
