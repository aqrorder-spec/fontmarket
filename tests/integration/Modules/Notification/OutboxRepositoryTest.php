<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Notification;

use DateTimeImmutable;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Domain\Entities\NotificationAttempt;
use Modules\Notification\Domain\Entities\NotificationTemplate;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Domain\Enums\AttemptStatus;
use Modules\Notification\Domain\Enums\OutboxStatus;
use Modules\Notification\Infrastructure\Outbox\DatabaseOutbox;
use Modules\Notification\Infrastructure\Repositories\NotificationAttemptRepository;
use Modules\Notification\Infrastructure\Repositories\NotificationTemplateRepository;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use Tests\Support\Notification\FixedClock;
use Tests\Support\TestCase;

/**
 * 1200 migration + repository round-trips on the SQLite test connection
 * (PRD §6.13; integration lane per CONVENTIONS.md — the migration class is
 * executed directly like the License migration tests, keeping this test
 * independent of module-migration discovery wiring).
 *
 * @covers \Modules\Notification\Database\Migrations\CreateNotificationTables
 * @covers \Modules\Notification\Infrastructure\Repositories\OutboxEventRepository
 * @covers \Modules\Notification\Infrastructure\Repositories\NotificationTemplateRepository
 * @covers \Modules\Notification\Infrastructure\Repositories\NotificationAttemptRepository
 */
final class OutboxRepositoryTest extends TestCase
{
    private ?CreateNotificationTables $migration = null;

    private OutboxEventRepository $events;

    private NotificationTemplateRepository $templates;

    private NotificationAttemptRepository $attempts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateNotificationTables();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('notification_attempts')) {
            $this->migration->up();
        }

        $clock = new FixedClock();

        $this->events    = new OutboxEventRepository(db(), $clock);
        $this->templates = new NotificationTemplateRepository(db(), $clock);
        $this->attempts  = new NotificationAttemptRepository(db(), $clock);
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()) — dropping the
        // tables here stranded every later lane (missing-table cascades).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testOutboxEventsTableIsCreatedWithExpectedColumns(): void
    {
        $this->assertTrue(\Tests\Support\Table::exists('outbox_events'));

        $columns = array_column(db()->getFieldData('outbox_events'), 'name');

        $this->assertEqualsCanonicalizing([
            'id', 'event_id', 'event_name', 'aggregate_id', 'occurred_at', 'source_module',
            'schema_version', 'payload', 'status', 'attempts', 'next_attempt_at', 'last_error',
            'created_at', 'updated_at',
        ], $columns);
    }

    public function testEventIdIsUnique(): void
    {
        $row = $this->newOutboxRow('OE-duplicate-1');

        $this->events->insert($row);

        $duplicate = false;

        try {
            $this->events->insert($row);
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            $duplicate = true;
        }

        $this->assertTrue($duplicate, 'Duplicate event_id must be rejected by the unique constraint.');
    }

    public function testFindDueReturnsPendingRowsInIdOrderAndHonorsBackoff(): void
    {
        $firstId   = $this->events->insert($this->newOutboxRow('OE-due-1', 'order.created'));
        $backoffId = $this->events->insert($this->newOutboxRow('OE-backoff-1', 'order.cancelled', '2026-12-18 13:00:00'));
        $doneId    = $this->events->insert($this->newOutboxRow('OE-done-1', 'payment.failed'));
        $secondId  = $this->events->insert($this->newOutboxRow('OE-due-2', 'order.paid'));

        $this->drainToProcessed($doneId);

        $due = $this->events->findDue(50, new DateTimeImmutable('2026-12-18 12:00:00'));

        $this->assertSame(
            [$firstId, $secondId],
            array_map(static fn (OutboxEvent $event): int => (int) $event->id, $due),
            'pending rows in id order; processed rows and rows inside their backoff window are excluded',
        );

        $dueLater = $this->events->findDue(50, new DateTimeImmutable('2026-12-18 13:00:00'));

        $this->assertContains(
            $backoffId,
            array_map(static fn (OutboxEvent $event): int => (int) $event->id, $dueLater),
            'a row becomes due again after its backoff deadline elapses',
        );
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 §1.6b, 2026-12-30): the ATOMIC claim's PENDING
     * arm honors the backoff window exactly like findDue — a pending row
     * rescheduled by another drain (next_attempt_at in the future) is NOT
     * claimable with zero backoff; once the window elapses it is. Before
     * the fix the pending arm claimed the row regardless of the window.
     */
    public function testAPendingRowInsideItsBackoffWindowIsNotClaimable(): void
    {
        $id = $this->events->insert($this->newOutboxRow('OE-claim-window-1', 'order.created', '2026-12-18 13:00:00'));

        // The window (12:00) has NOT elapsed — the row is inside its backoff.
        $claimed = $this->events->claim(
            $id,
            new DateTimeImmutable('2026-12-18 12:00:00'),
            new DateTimeImmutable('2026-12-18 12:05:00'),
        );

        $this->assertFalse($claimed, 'PM-AUD-05 §1.6b: a pending row inside its backoff window is not claimable.');

        $row = $this->events->findById($id);
        $this->assertSame(OutboxStatus::Pending, $row?->status, 'The refused claim leaves the row pending.');

        // Once the window elapses the row is claimable (mirroring findDue).
        $claimedLater = $this->events->claim(
            $id,
            new DateTimeImmutable('2026-12-18 13:00:00'),
            new DateTimeImmutable('2026-12-18 13:05:00'),
        );

        $this->assertTrue($claimedLater, 'The row becomes claimable exactly when its window elapses.');
    }

    public function testMarkProcessingSetsLeaseThenTerminalStatesPersist(): void
    {
        $id = $this->events->insert($this->newOutboxRow('OE-lifecycle-1'));

        $this->assertTrue($this->events->claim($id, new DateTimeImmutable('2026-12-18 12:00:00'), new DateTimeImmutable('2026-12-18 12:05:00')));

        $claimed = $this->events->findById($id);

        $this->assertSame(OutboxStatus::Processing, $claimed?->status);
        $this->assertSame('2026-12-18 12:05:00', $claimed?->nextAttemptAt);

        // A lease still in the future shields the row from re-selection.
        $this->assertCount(0, $this->events->findDue(50, new DateTimeImmutable('2026-12-18 12:01:00')));

        // PM5-REM-02: the terminal write carries the claimant's lease.
        $this->assertTrue($this->events->markProcessed($id, new DateTimeImmutable('2026-12-18 12:05:00')));

        $this->assertSame(OutboxStatus::Processed, $this->events->findById($id)?->status);
        $this->assertNull($this->events->findById($id)?->nextAttemptAt);
    }

    public function testRescheduleAndTerminalFailurePersist(): void
    {
        $id = $this->events->insert($this->newOutboxRow('OE-retry-1'));

        // PM5-REM-02: every terminal write rides a CLAIM (claim → fenced
        // reschedule → re-claim → fenced markFailed — the processor's own
        // discipline, mirrored by the lane).
        $leaseA = new DateTimeImmutable('2026-12-18 12:05:00');
        $this->assertTrue($this->events->claim($id, new DateTimeImmutable('2026-12-18 12:00:00'), $leaseA));

        $this->assertTrue($this->events->reschedule($id, 1, new DateTimeImmutable('2026-12-18 12:00:02'), 'subscriber exploded', $leaseA));

        $retried = $this->events->findById($id);

        $this->assertSame(OutboxStatus::Pending, $retried?->status);
        $this->assertSame(1, $retried?->attempts);
        $this->assertSame('2026-12-18 12:00:02', $retried?->nextAttemptAt);
        $this->assertSame('subscriber exploded', $retried?->lastError);

        $leaseB = new DateTimeImmutable('2026-12-18 13:05:00');
        $this->assertTrue($this->events->claim($id, new DateTimeImmutable('2026-12-18 13:00:00'), $leaseB));

        $this->assertTrue($this->events->markFailed($id, 5, 'persistent failure', $leaseB));

        $failed = $this->events->findById($id);

        $this->assertSame(OutboxStatus::Failed, $failed?->status);
        $this->assertSame(5, $failed?->attempts);
        $this->assertNull($failed?->nextAttemptAt);
    }

    public function testMutationOfUnknownRowIsRejected(): void
    {
        $this->expectException(\Modules\Notification\Domain\Exceptions\OutboxRowNotFound::class);

        $this->events->markProcessed(999999, new DateTimeImmutable('2026-12-18 12:05:00'));
    }

    /**
     * PM5-REM-02 helper: claim under a lease, then the fenced terminal
     * write (the processor's own discipline).
     */
    private function drainToProcessed(int $id): void
    {
        $lease = new DateTimeImmutable('2026-12-18 12:05:00');

        $this->assertTrue($this->events->claim($id, new DateTimeImmutable('2026-12-18 12:00:00'), $lease));
        $this->assertTrue($this->events->markProcessed($id, $lease));
    }

    public function testAttemptRepositoryRoundTripAndForeignKey(): void
    {
        $outboxId = $this->events->insert($this->newOutboxRow('OE-attempt-1'));

        $this->attempts->insert(new NotificationAttempt(
            id: null,
            outboxEventId: $outboxId,
            recipient: 'buyer42@example.test',
            status: AttemptStatus::Sent,
            templateKey: 'email.order_receipt',
        ));

        $attempts = $this->attempts->listForOutboxEvent($outboxId);

        $this->assertCount(1, $attempts);
        $this->assertSame(AttemptStatus::Sent, $attempts[0]->status);
        $this->assertSame('buyer42@example.test', $attempts[0]->recipient);
        $this->assertSame('email', $attempts[0]->channel);
        $this->assertSame('2026-12-18 12:00:00', $attempts[0]->createdAt);

        $orphanRejected = false;

        try {
            $this->attempts->insert(new NotificationAttempt(
                id: null,
                outboxEventId: $outboxId + 100000,
                recipient: 'orphan@example.test',
                status: AttemptStatus::Failed,
            ));
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            $orphanRejected = true;
        }

        $this->assertTrue($orphanRejected, 'Attempts without an outbox row must be rejected (FK RESTRICT).');
    }

    public function testTemplateVersionsAreUniqueAndLatestWins(): void
    {
        $firstId = $this->templates->insert(new NotificationTemplate(
            id: null,
            templateKey: 'email.order_receipt',
            name: 'Order receipt v1',
            subject: 'Subject v1',
            bodyHtml: '<p>v1</p>',
            version: 1,
            isActive: true,
        ));

        $duplicateVersion = false;

        try {
            $this->templates->insert(new NotificationTemplate(
                id: null,
                templateKey: 'email.order_receipt',
                name: 'Order receipt v1 again',
                subject: 'Subject v1',
                bodyHtml: '<p>v1</p>',
                version: 1,
                isActive: true,
            ));
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            $duplicateVersion = true;
        }

        $this->assertTrue($duplicateVersion, 'Duplicate (template_key, version) must be rejected.');

        $this->templates->insert(new NotificationTemplate(
            id: null,
            templateKey: 'email.order_receipt',
            name: 'Order receipt v2',
            subject: 'Subject v2',
            bodyHtml: '<p>v2</p>',
            version: 2,
            isActive: true,
        ));

        $this->templates->deactivate($firstId);

        $latest = $this->templates->findLatest('email.order_receipt');

        $this->assertNotNull($latest);
        $this->assertSame(2, $latest->version);
        $this->assertSame('Subject v2', $latest->subject);

        $active = $this->templates->findActive('email.order_receipt');

        $this->assertNotNull($active);
        $this->assertSame(2, $active->version, 'inactive history rows are hidden from findActive');

        $this->templates->setActive((int) $latest->id, false);

        $this->assertNull($this->templates->findActive('email.order_receipt'));
        $this->assertNotNull($this->templates->findLatest('email.order_receipt'), 'rows are kept, never deleted');

        $list = $this->templates->listLatestVersions();

        $this->assertCount(1, $list);
        $this->assertSame('email.order_receipt', $list[0]->templateKey);
    }

    public function testDatabaseOutboxAppendFeedsTheRepository(): void
    {
        $outbox = new DatabaseOutbox(db(), new FixedClock());

        $outbox->append(new class () extends \Common\Events\DomainEvent {
            public function eventName(): string
            {
                return 'delivery.download_completed';
            }

            public function aggregateId(): int|string
            {
                return 77;
            }

            public function payload(): array
            {
                return ['buyer_id' => 42, 'asset_version_id' => 9];
            }
        });

        $due = $this->events->findDue(50, new DateTimeImmutable('2026-12-18 12:00:00'));

        $this->assertCount(1, $due);
        $this->assertSame('delivery.download_completed', $due[0]->eventName);
        $this->assertSame('delivery', $due[0]->sourceModule);
        $this->assertSame(['buyer_id' => 42, 'asset_version_id' => 9], $due[0]->payload);
    }

    private function newOutboxRow(string $eventId, string $eventName = 'order.created', ?string $nextAttemptAt = null): OutboxEvent
    {
        return new OutboxEvent(
            id: null,
            eventId: $eventId,
            eventName: $eventName,
            aggregateId: '1001',
            occurredAt: '2026-12-18 12:00:00',
            sourceModule: explode('.', $eventName)[0],
            schemaVersion: 1,
            payload: ['order_id' => 1001, 'buyer_id' => 42],
            status: OutboxStatus::Pending,
            attempts: 0,
            nextAttemptAt: $nextAttemptAt,
        );
    }
}
