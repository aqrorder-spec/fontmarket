<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Notification;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Events\EventDispatcher;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Application\ReplayOutboxEvent;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Domain\Enums\OutboxStatus;
use Modules\Notification\Domain\Exceptions\OutboxRowNotFound;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM-RIDER-03 (PM-AUD-05 PM5-NOT-04 tooling half, 2027-01-01): the
 * operator replay surface — `spark outbox:replay <event_id>
 * --by=<operatorUserId>` — and the attempts-in-claim semantics.
 *
 *   - a DEAD LETTER (terminal 'failed') replays through the drain's own
 *     machinery (claimForReplay → dispatch under the original name →
 *     fenced terminal write) to 'processed', consuming one attempts
 *     budget, with the operator's audit row (outbox.replayed);
 *   - the gate is real: an actor without notification.templates.manage
 *     is refused and the row is untouched; an unknown event_id is the
 *     typed refusal;
 *   - an ACTIVE foreign lease is respected (a live drain's row is
 *     untouchable — the PM5-REM-02 fence);
 *   - claim() consumes the attempts budget IN the claim: a crashed
 *     drain's try counts the moment the row is re-claimable (a row
 *     repeatedly crashed could previously stay forever at attempts=0).
 *
 * @covers PM5-NOT-04
 */
final class OutboxReplayTest extends TestCase
{
    private OutboxEventRepository $events;

    /** @var list<string> */
    private array $dispatched = [];

    private object $clock;

    protected function setUp(): void
    {
        parent::setUp();

        // The standing harness gap (the TemplateCommandsBoundaryTest
        // precedent): the unit harness never registers the module
        // services, so auditWriter cannot resolve without this.
        \Config\Services::registerModules();

        if (! Table::exists('notification_attempts')) {
            (new CreateNotificationTables())->up();
        }

        $this->clock = new class ('2026-12-18 12:00:00') implements \Common\Time\Clock {
            private \DateTimeImmutable $now;

            public function __construct(string $start)
            {
                $this->now = new \DateTimeImmutable($start, new \DateTimeZone('UTC'));
            }

            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }

            public function nowString(): string
            {
                return $this->now->format('Y-m-d H:i:s');
            }

            public function advance(int $seconds): void
            {
                $this->now = $this->now->modify(sprintf('+%d seconds', $seconds));
            }
        };

        $this->events = new OutboxEventRepository(db(), $this->clock);
    }

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testADeadLetterReplaysThroughTheDrainMachineryToProcessed(): void
    {
        $eventId = 'OE-replay-dead-letter-0001';

        $this->insertRow($eventId, 'order.fulfilled', OutboxStatus::Failed, 5);

        $command = $this->command();

        $after = $command->handle($this->operatorActor(), $eventId);

        self::assertSame('processed', $after->status->value, 'The dead letter is replayed to processed through the drain machinery.');
        self::assertSame(6, $after->attempts, 'The replay claim consumed one attempts budget.');
        self::assertSame(['order.fulfilled'], $this->dispatched, 'The row was re-dispatched under its ORIGINAL event name.');

        $audit = db()->table('audit_logs')->where('action', 'outbox.replayed')->get()->getRowArray();

        self::assertNotNull($audit, 'The operator action lands its audit row.');
        self::assertSame('outbox_event', $audit['target_type']);
        self::assertSame((int) $this->events->findByEventId($eventId)->id, (int) $audit['target_id']);

        $context = json_decode((string) $audit['context'], true);

        self::assertSame($eventId, $context['event_id']);
        self::assertSame('order.fulfilled', $context['event_name']);
        self::assertSame(701, (int) $context['operator_id']);
        self::assertTrue($context['performed'] === true);
    }

    public function testTheReplayIsRefusedForAnActorWithoutTheOperatorPermission(): void
    {
        $eventId = 'OE-replay-refused-0001';

        $this->insertRow($eventId, 'order.fulfilled', OutboxStatus::Failed, 5);

        try {
            $this->command()->handle($this->buyerActor(), $eventId);
            self::fail('A buyer is refused at the permission gate.');
        } catch (AuthorizationDeniedException $refused) {
            self::assertStringContainsString('notification.templates.manage', $refused->getMessage());
        }

        $row = $this->events->findByEventId($eventId);

        self::assertSame('failed', $row->status->value, 'The row is untouched by the refused replay.');
        self::assertSame(5, $row->attempts);
        self::assertSame([], $this->dispatched, 'Nothing was dispatched.');

        self::assertSame(0, db()->table('audit_logs')->where('action', 'outbox.replayed')->countAllResults(), 'No audit row for the refused replay.');
    }

    public function testAnUnknownEventIdIsTheTypedRefusal(): void
    {
        try {
            $this->command()->handle($this->operatorActor(), 'OE-does-not-exist');
            self::fail('An unknown event_id is the typed refusal.');
        } catch (OutboxRowNotFound $refused) {
            self::assertStringContainsString('OE-does-not-exist', $refused->getMessage());
        }
    }

    public function testAnActiveForeignLeaseIsRespectedByTheReplay(): void
    {
        $eventId = 'OE-replay-leased-0001';

        // A live drain holds the row: processing with a lease 300 s out.
        $this->insertRow($eventId, 'order.fulfilled', OutboxStatus::Processing, 1, nextAttemptAt: '2026-12-18 12:05:00');

        $after = $this->command()->handle($this->operatorActor(), $eventId);

        self::assertSame('processing', $after->status->value, 'The live drain keeps its row.');
        self::assertSame('2026-12-18 12:05:00', $after->nextAttemptAt, 'The foreign lease is intact.');
        self::assertSame(1, $after->attempts, 'No attempts budget was consumed by the fenced replay.');

        $context = json_decode((string) db()->table('audit_logs')->where('action', 'outbox.replayed')->get()->getRowArray()['context'], true);

        self::assertFalse($context['performed'], 'The audit row records the honest verdict: the replay was fenced out.');

        self::assertSame([], $this->dispatched, 'Nothing was dispatched under a foreign claim.');
    }

    public function testAClaimConsumesTheAttemptsBudgetAndAReclaimCountsTheCrashedTry(): void
    {
        $eventId = 'OE-claim-budget-0001';

        $id = $this->insertRow($eventId, 'order.fulfilled', OutboxStatus::Pending, 0);

        $now = $this->clock->now();

        self::assertTrue($this->events->claim($id, $now, $now->modify('+300 seconds')), 'The first claim lands.');
        self::assertSame(1, $this->events->findById($id)->attempts, 'PM-RIDER-03 (PM5-NOT-04): the claim CONSUMES the budget — a crashed drain\'s try counts.');

        // The lease elapses (the drain died mid-flight; crash recovery).
        $this->clock->advance(301);

        $later = $this->clock->now();

        self::assertTrue($this->events->claim($id, $later, $later->modify('+300 seconds')), 'The recovery re-claim lands.');
        self::assertSame(2, $this->events->findById($id)->attempts, 'The re-claim counts the crashed drain\'s try — a row repeatedly crashed can no longer stay at attempts=0.');
    }

    // ----------------------------------------------------------------

    private function command(): ReplayOutboxEvent
    {
        $dispatcher = new EventDispatcher();

        $dispatcher->subscribe('order.fulfilled', function (): void {
            $this->dispatched[] = 'order.fulfilled';
        });

        $processor = new OutboxProcessor($this->events, $dispatcher, $this->clock);

        return new ReplayOutboxEvent($this->events, $processor, service('auditWriter'));
    }

    private function insertRow(
        string $eventId,
        string $eventName,
        OutboxStatus $status,
        int $attempts,
        ?string $nextAttemptAt = null,
    ): int {
        $entity = new OutboxEvent(
            null,
            $eventId,
            $eventName,
            '1001',
            '2026-12-18 12:00:00',
            'order',
            1,
            ['order_id' => 1001, 'buyer_id' => 42],
            $status,
            $attempts,
            $nextAttemptAt,
            null,
        );

        return $this->events->insert($entity);
    }

    private function operatorActor(): ActorContext
    {
        return new ActorContext(
            701,
            'replay-operator@example.test',
            ['admin'],
            [Permissions::NOTIFICATION_TEMPLATES_MANAGE],
            'pm_rider_03_replay',
        );
    }

    private function buyerActor(): ActorContext
    {
        return new ActorContext(
            702,
            'replay-buyer@example.test',
            ['buyer'],
            [],
            'pm_rider_03_replay',
        );
    }
}
