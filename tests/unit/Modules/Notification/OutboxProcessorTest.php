<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use Common\Events\DomainEvent;
use Common\Events\EventDispatcher;
use DateTimeImmutable;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Application\ReplayedDomainEvent;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Domain\Enums\OutboxStatus;
use Modules\Notification\Domain\Exceptions\OutboxRowNotFound;
use RuntimeException;
use Tests\Support\Notification\FixedClock;
use Tests\Support\Notification\InMemoryOutboxEventRepository;
use Tests\Support\TestCase;

/**
 * OutboxProcessor behavior with in-memory rows and a real EventDispatcher:
 * replay-by-event-name, exponential backoff on failure, terminal failure
 * after OUTBOX_MAX_ATTEMPTS, and lease-expiry crash recovery.
 *
 * @covers \Modules\Notification\Application\OutboxProcessor::process
 */
final class OutboxProcessorTest extends TestCase
{
    private InMemoryOutboxEventRepository $events;

    private EventDispatcher $dispatcher;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->events     = new InMemoryOutboxEventRepository();
        $this->dispatcher = new EventDispatcher();
    }

    public function testHappyPathReplaysEventsToSubscribersByEventName(): void
    {
        $seen = [];

        $this->dispatcher->subscribe('order.created', static function (DomainEvent $event) use (&$seen): void {
            $seen[] = ['name' => $event->eventName(), 'payload' => $event->payload(), 'aggregate' => (string) $event->aggregateId()];
        });
        $this->dispatcher->subscribe('payment.succeeded', static function (DomainEvent $event) use (&$seen): void {
            $seen[] = ['name' => $event->eventName(), 'payload' => $event->payload(), 'aggregate' => (string) $event->aggregateId()];
        });

        $firstId  = $this->appendRow('order.created', ['order_id' => 1001, 'buyer_id' => 42]);
        $secondId = $this->appendRow('payment.succeeded', ['payment_id' => 55]);

        $published = $this->processor()->process(10);

        $this->assertSame(2, $published);

        $this->assertSame(
            [
                ['name' => 'order.created', 'payload' => ['order_id' => 1001, 'buyer_id' => 42], 'aggregate' => '1001'],
                ['name' => 'payment.succeeded', 'payload' => ['payment_id' => 55], 'aggregate' => '1001'],
            ],
            $seen,
        );

        $this->assertSame(OutboxStatus::Processed, $this->events->findById($firstId)?->status);
        $this->assertSame(OutboxStatus::Processed, $this->events->findById($secondId)?->status);
    }

    public function testSubscriberReceivesReplayedDomainEventCarryingSchemaVersion(): void
    {
        $captured = null;

        $this->dispatcher->subscribe('license.entitlement_granted', static function (DomainEvent $event) use (&$captured): void {
            $captured = $event;
        });

        $this->appendRow('license.entitlement_granted', ['order_id' => 9], 0, 3);

        $this->processor()->process(10);

        $this->assertInstanceOf(ReplayedDomainEvent::class, $captured);
        $this->assertSame(3, $captured?->schemaVersion);
        $this->assertSame('license.entitlement_granted', $captured?->eventName());
    }

    public function testSubscriberFailureReschedulesWithExponentialBackoff(): void
    {
        $this->dispatcher->subscribe('order.created', static function (): void {
            throw new RuntimeException('subscriber exploded');
        });

        $id = $this->appendRow('order.created', ['order_id' => 1]);

        $published = $this->processor()->process(10);

        $this->assertSame(0, $published);

        $row = $this->events->findById($id);

        $this->assertNotNull($row);
        $this->assertSame(OutboxStatus::Pending, $row->status);
        $this->assertSame(1, $row->attempts);
        // FixedClock now = 12:00:00; backoff 2^1 = 2 seconds.
        $this->assertSame('2026-12-18 12:00:02', $row->nextAttemptAt);
        $this->assertSame('subscriber exploded', $row->lastError);

        // Not due again before the backoff elapses.
        $this->assertCount(0, $this->events->findDue(10, new DateTimeImmutable('2026-12-18 12:00:01')));
        $this->assertCount(1, $this->events->findDue(10, new DateTimeImmutable('2026-12-18 12:00:02')));
    }

    public function testFailureAfterMaxAttemptsMarksRowFailedTerminally(): void
    {
        $this->dispatcher->subscribe('order.created', static function (): void {
            throw new RuntimeException('persistent failure');
        });

        // attempts = OUTBOX_MAX_ATTEMPTS - 1: this pass is the final try.
        $id = $this->appendRow('order.created', ['order_id' => 1], 4);

        $this->processor()->process(10);

        $row = $this->events->findById($id);

        $this->assertNotNull($row);
        $this->assertSame(OutboxStatus::Failed, $row->status);
        $this->assertSame(5, $row->attempts);
        $this->assertSame('persistent failure', $row->lastError);
        $this->assertNull($row->nextAttemptAt);

        // Terminal row is no longer selected by the drain.
        $this->assertCount(0, $this->events->findDue(10, new DateTimeImmutable('2026-12-19 00:00:00')));
    }

    public function testProcessingRowsPastTheirLeaseAreReclaimed(): void
    {
        $seen = 0;

        $this->dispatcher->subscribe('order.created', static function () use (&$seen): void {
            $seen++;
        });

        $id = $this->appendRow('order.created', ['order_id' => 1]);

        // Simulate a crashed drain: the row was claimed with a lease that has
        // since elapsed.
        $this->events->claim($id, new DateTimeImmutable('2026-12-18 10:59:00'), new DateTimeImmutable('2026-12-18 11:00:00'));

        $this->assertSame(1, $this->processor()->process(10));
        $this->assertSame(1, $seen);
        $this->assertSame(OutboxStatus::Processed, $this->events->findById($id)?->status);
    }

    public function testMutationOfAMissingRowThrowsOutboxRowNotFound(): void
    {
        $this->expectException(OutboxRowNotFound::class);

        $this->events->markProcessed(999, new DateTimeImmutable('2026-12-18 12:05:00'));
    }

    private function processor(): OutboxProcessor
    {
        return new OutboxProcessor($this->events, $this->dispatcher, new FixedClock());
    }

    /**
     * Append a pending row and return its id.
     */
    private function appendRow(string $eventName, array $payload, int $attempts = 0, int $schemaVersion = 1): int
    {
        return $this->events->insert(new OutboxEvent(
            id: null,
            eventId: sprintf('OE-unit-%d', ++$this->sequence),
            eventName: $eventName,
            aggregateId: '1001',
            occurredAt: '2026-12-18 12:00:00',
            sourceModule: explode('.', $eventName)[0],
            schemaVersion: $schemaVersion,
            payload: $payload,
            status: OutboxStatus::Pending,
            attempts: $attempts,
        ));
    }

    // ----------------------------------------------------------------
    // OUT-001 (wave 3): the atomic claim — a lost claim skips the row
    // ----------------------------------------------------------------

    public function testARowClaimedByAnotherDrainIsSkippedNotRepublished(): void
    {
        $seen = 0;

        $this->dispatcher->subscribe('order.created', static function () use (&$seen): void {
            $seen++;
        });

        $id = $this->appendRow('order.created', ['order_id' => 1]);

        // Another drain claimed the row between our findDue scan and our
        // claim attempt (its lease still holds): our claim returns false
        // and the row is SKIPPED this pass — never republished under a
        // foreign claim.
        $this->assertTrue($this->events->claim(
            $id,
            new DateTimeImmutable('2026-12-18 12:00:00'),
            new DateTimeImmutable('2026-12-18 12:05:00'),
        ));

        // Our pass: the row still shows due to OUR scan snapshot, but the
        // claim refuses it (the other drain's lease holds).
        $this->assertSame(0, $this->processor()->process(10));
        $this->assertSame(0, $seen, 'The subscriber never fires under a foreign claim.');

        // The row is still processing under the OTHER drain's lease.
        $this->assertSame(OutboxStatus::Processing, $this->events->findById($id)?->status);
        $this->assertSame('2026-12-18 12:05:00', $this->events->findById($id)?->nextAttemptAt);
    }

    public function testACompletedRowIsNeverReclaimed(): void
    {
        $id = $this->appendRow('order.created', ['order_id' => 1]);

        // PM5-REM-02: the terminal write rides a claim (the fenced
        // discipline; a stale lease moves nothing).
        $lease = new DateTimeImmutable('2026-12-18 12:05:00');

        $this->assertTrue($this->events->claim($id, new DateTimeImmutable('2026-12-18 12:00:00'), $lease));
        $this->assertTrue($this->events->markProcessed($id, $lease));

        // A processed row is terminal: the claim refuses it even though a
        // stale scan snapshot still holds it.
        $this->assertFalse($this->events->claim(
            $id,
            new DateTimeImmutable('2026-12-18 12:00:00'),
            new DateTimeImmutable('2026-12-18 12:06:00'),
        ));
    }

    // ----------------------------------------------------------------
    // PM5-REM-02 (PM-AUD-05 PM5-NOT-02b): the processor fences its
    // terminal writes with its own lease
    // ----------------------------------------------------------------

    public function testAStaleDrainsTerminalWritesAreFencedOut(): void
    {
        $id = $this->appendRow('order.created', ['order_id' => 1]);

        // Drain A claims the row under lease L1...
        $l1 = new DateTimeImmutable('2026-12-18 12:00:00');
        $this->assertTrue($this->events->claim($id, $l1, $l1->modify('+300 seconds')));

        // ...the drain runs slower than its 300 s lease; the lease elapses;
        // drain B re-claims the row under L2.
        $l2Now = new DateTimeImmutable('2026-12-18 12:06:00');
        $l2    = $l2Now->modify('+300 seconds');
        $this->assertTrue($this->events->claim($id, $l2Now, $l2));

        // Drain A (stale) reaches its terminal write with its EXPIRED lease:
        // the fenced write must move NOTHING — the row belongs to drain B.
        $this->assertFalse($this->events->markProcessed($id, $l1->modify('+300 seconds')));

        $row = $this->events->findById($id);

        $this->assertNotNull($row);
        $this->assertSame(OutboxStatus::Processing, $row->status, 'the stale drain fenced out — the row still processing under the NEW lease.');
        $this->assertSame($l2->format('Y-m-d H:i:s'), $row->nextAttemptAt);

        // The stale reschedule is fenced out identically (it must not
        // resurrect the row to pending under drain B's claim).
        $this->assertFalse($this->events->reschedule(
            $id,
            1,
            new DateTimeImmutable('2026-12-18 12:00:30'),
            'stale drain attempted a reschedule',
            $l1->modify('+300 seconds'),
        ));

        $row = $this->events->findById($id);

        $this->assertNotNull($row);
        $this->assertSame(OutboxStatus::Processing, $row->status);
        // PM-RIDER-03 (PM5-NOT-04): attempts now advances IN THE CLAIM —
        // each drain's try counts (the fenced-out stale write still moved
        // nothing: status + lease intact below).
        $this->assertSame(2, $row->attempts, 'both drains\' claims consumed budget; the stale reschedule still moved nothing.');
    }

    public function testAMarkProcessedFailureAbortsTheDrainLoudly(): void
    {
        $this->dispatcher->subscribe('order.created', static function (): void {
            // The dispatch SUCCEEDED — only the terminal write fails.
        });

        $events = new MarkProcessedThrowingRepository();

        $id = $events->insert(new OutboxEvent(
            id: null,
            eventId: 'OE-pm5n02-fence',
            eventName: 'order.created',
            aggregateId: '1001',
            occurredAt: '2026-12-18 12:00:00',
            sourceModule: 'order',
            schemaVersion: 1,
            payload: ['order_id' => 1],
            status: OutboxStatus::Pending,
            attempts: 0,
        ));

        $processor = new OutboxProcessor($events, $this->dispatcher, new FixedClock());

        try {
            $processor->process(10);
            self::fail('A failing terminal write must abort the drain loudly.');
        } catch (RuntimeException $failure) {
            self::assertSame('markProcessed exploded', $failure->getMessage());
        }

        $row = $events->findById($id);

        self::assertNotNull($row);
        // PM-RIDER-03 (PM5-NOT-04): the claim consumed one budget;
        // handleFailure never ran — the status and last error prove it
        // (a terminal-write failure is NOT a delivery failure; the row
        // recovers by its lease).
        self::assertSame(1, $row->attempts);
        self::assertNotSame(OutboxStatus::Failed, $row->status);
    }
}

/**
 * PM5-REM-02 lane double: WRAPS the shared in-memory repository (the fake
 * is final — the 530febb lesson); the terminal write markProcessed dies
 * (a DB failure at the commit boundary), AFTER the dispatch already
 * succeeded.
 */
final class MarkProcessedThrowingRepository implements \Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    private int $sequence = 0;

    private InMemoryOutboxEventRepository $inner;

    public function __construct()
    {
        $this->inner = new InMemoryOutboxEventRepository();
    }

    public function insert(OutboxEvent $event): int
    {
        return $this->inner->insert($event);
    }

    public function findById(int $id): ?OutboxEvent
    {
        return $this->inner->findById($id);
    }

    public function findDue(int $limit, DateTimeImmutable $now): array
    {
        return $this->inner->findDue($limit, $now);
    }

    public function findByEventId(string $eventId): ?OutboxEvent
    {
        return $this->inner->findByEventId($eventId);
    }

    public function claimForReplay(int $id, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool
    {
        return $this->inner->claimForReplay($id, $now, $leaseUntil);
    }

    public function claim(int $id, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool
    {
        return $this->inner->claim($id, $now, $leaseUntil);
    }

    public function markProcessed(int $id, DateTimeImmutable $lease): bool
    {
        throw new RuntimeException('markProcessed exploded');
    }

    public function markFailed(int $id, int $attempts, string $lastError, DateTimeImmutable $lease): bool
    {
        return $this->inner->markFailed($id, $attempts, $lastError, $lease);
    }

    public function reschedule(int $id, int $attempts, DateTimeImmutable $nextAttemptAt, string $lastError, DateTimeImmutable $lease): bool
    {
        return $this->inner->reschedule($id, $attempts, $nextAttemptAt, $lastError, $lease);
    }
}
