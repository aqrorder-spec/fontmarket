<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use Common\Events\DomainEvent;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Infrastructure\Outbox\DatabaseOutbox;
use Tests\Support\Notification\FixedClock;
use Tests\Support\TestCase;

/**
 * DatabaseOutbox::append() row shape on the SQLite test connection
 * (transactional outbox, ADR-0011; unit lane per module spec — the
 * migration is executed directly like the License migration tests).
 *
 * @covers \Modules\Notification\Infrastructure\Outbox\DatabaseOutbox::append
 * @covers \Modules\Notification\Infrastructure\Outbox\DatabaseOutbox::sourceModuleOf
 */
final class DatabaseOutboxTest extends TestCase
{
    private ?CreateNotificationTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateNotificationTables();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('notification_attempts')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()) — dropping the
        // tables here stranded every later lane (missing-table cascades).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testAppendWritesPendingRowWithExpectedShape(): void
    {
        $outbox = new DatabaseOutbox(db(), new FixedClock());

        $outbox->append($this->event('order.created', 1001, ['order_id' => 1001, 'buyer_id' => 42], 2));

        $row = db()->table('outbox_events')->where('event_name', 'order.created')->get()->getRowArray();

        $this->assertNotNull($row);

        $this->assertMatchesRegularExpression('/^OE-.{6,}$/', (string) $row['event_id']);
        $this->assertLessThanOrEqual(40, strlen((string) $row['event_id']));
        $this->assertSame('order.created', $row['event_name']);
        $this->assertSame('1001', (string) $row['aggregate_id']);
        $this->assertSame('2026-12-18 12:00:00', (string) $row['occurred_at']);
        $this->assertSame('order', $row['source_module']);
        $this->assertSame(2, (int) $row['schema_version']);
        $this->assertSame(
            ['order_id' => 1001, 'buyer_id' => 42],
            json_decode((string) $row['payload'], true),
        );
        $this->assertSame('pending', (string) $row['status']);
        $this->assertSame(0, (int) $row['attempts']);
        $this->assertNull($row['next_attempt_at']);
        $this->assertNull($row['last_error']);
        $this->assertSame('2026-12-18 12:00:00', (string) $row['created_at']);
        $this->assertSame('2026-12-18 12:00:00', (string) $row['updated_at']);
    }

    /**
     * @dataProvider provideEventNames
     */
    public function testAppendExtractsSourceModuleBeforeFirstDot(string $eventName, ?string $expected): void
    {
        $this->assertSame($expected, DatabaseOutbox::sourceModuleOf($eventName));
    }

    /**
     * @return list<array{string, string|null}>
     */
    public static function provideEventNames(): array
    {
        return [
            ['catalog.product_published', 'catalog'],
            ['finance.payout_requested', 'finance'],
            ['creator.application_approved', 'creator'],
            ['license.entitlement_granted', 'license'],
            ['ping', null],
            ['.dot-first', null],
        ];
    }

    public function testAppendRecordsDotlessSourceModuleAsNull(): void
    {
        $outbox = new DatabaseOutbox(db(), new FixedClock());

        $outbox->append($this->event('ping', 7, ['ok' => true]));

        $row = db()->table('outbox_events')->where('event_name', 'ping')->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertNull($row['source_module']);
    }

    public function testAppendDoesNotSwallowFailures(): void
    {
        $outbox = new DatabaseOutbox(db(), new FixedClock());

        // A non-JSON-serializable payload is a kernel contract violation:
        // the exception must propagate (and roll back with the caller's
        // transaction) — there is deliberately no catch in DatabaseOutbox.
        // (Closures silently encode as {} — NAN actually trips encoding.)
        $badPayload = [
            'value' => \NAN,
        ];

        $this->expectException(\JsonException::class);

        $outbox->append($this->event('order.created', 1, $badPayload));
    }

    /**
     * Minimal DomainEvent double (anonymous class keeps this test file
     * self-contained; production events come from other modules).
     */
    private function event(string $name, int|string $aggregateId, array $payload, int $schemaVersion = 1): DomainEvent
    {
        return new class ($name, $aggregateId, $payload, $schemaVersion) extends DomainEvent {
            public function __construct(
                private readonly string $eventNameValue,
                private readonly string|int $aggregateIdValue,
                private readonly array $payloadValue,
                int $schemaVersion,
            ) {
                // Fixed occurred_at: the real wall clock would differ from the
                // row-shape expectations below (occurred_at == clock time).
                parent::__construct(new \DateTimeImmutable('2026-12-18 12:00:00'));
                $this->schemaVersion = $schemaVersion;
            }

            public function eventName(): string
            {
                return $this->eventNameValue;
            }

            public function aggregateId(): int|string
            {
                return $this->aggregateIdValue;
            }

            public function payload(): array
            {
                return $this->payloadValue;
            }
        };
    }
}
