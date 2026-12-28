<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Common\Events\DomainEvent;
use Common\Events\EventDispatcher;
use Common\Time\SystemClock;
use Modules\Analytics\Config\Services as AnalyticsServices;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use RuntimeException;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ANA-01, 2026-12-28): the audit's
 * executed probe as a lane on the real engine. The outbox delivers at
 * least once — OutboxProcessor dispatches then marks processed in two
 * steps, the wildcard handlers run FIRST, and a later named subscriber's
 * failure retries the row (up to OUTBOX_MAX_ATTEMPTS). Before the fix every
 * retry appended the analytics fact again: one outbox row, three drains,
 * three analytics_events rows (observed on the user-space MySQL 8.4.10).
 *
 * The sink's idempotency key is the outbox event id (analytics_events.
 * event_id UNIQUE) — three drains over one failing row must leave ONE fact
 * while the retries demonstrably happened (attempts climbs, the row stays
 * pending). The wildcard is wired exactly as Analytics\Config\Services::
 * register() wires it; the dispatcher is this lane's own (never the shared
 * one), so no other lane sees the subscription.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*); without it the lane
 * skips — the SQLite run executes the same statements but is not InnoDB
 * evidence. The lane's RED was observed LOCALLY first (the 2026-12-28
 * mandate).
 *
 * @covers PM4-ANA-01
 */
final class AnalyticsRedeliveryMySqlTest extends MysqlConcurrencyTestCase
{
    private const EVENT = 'probe.pm4_payment_succeeded';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    protected function tearDown(): void
    {
        if (db()->table('analytics_events')->where('event_name', self::EVENT)->countAllResults() > 0) {
            db()->table('analytics_events')->where('event_name', self::EVENT)->delete();
        }

        parent::tearDown();
    }

    public function testThreeDrainsOverOneFailingOutboxRowLeaveOneAnalyticsFact(): void
    {
        $clock  = new SystemClock();
        $events = new OutboxEventRepository(db(), $clock);

        $outboxId = $events->insert(new OutboxEvent(
            null,
            'OE-PM4-' . substr(bin2hex(random_bytes(6)), 0, 12),
            self::EVENT,
            '1',
            $clock->nowString(),
            'Payment',
            1,
            ['buyer_id' => 42, 'amount_minor' => 50000],
        ));

        $dispatcher = new EventDispatcher();
        $dispatcher->subscribeToAll(static function (DomainEvent $event): void {
            AnalyticsServices::domainEventRecorder()->recordDomainEvent($event);
        });
        // A LATER named subscriber that fails every time — the "mail is
        // down" shape: the row's failure, retried with backoff.
        $dispatcher->subscribe(self::EVENT, static function (): void {
            throw new RuntimeException('probe: downstream subscriber down');
        });

        $processor = new OutboxProcessor($events, $dispatcher, $clock);

        for ($pass = 1; $pass <= 3; $pass++) {
            $processor->process(10);

            // Skip the real backoff sleep: the row is due again at once.
            db()->table('outbox_events')->where('id', $outboxId)->update([
                'next_attempt_at' => $clock->now()->modify('-1 second')->format('Y-m-d H:i:s'),
            ]);
        }

        $outbox = db()->table('outbox_events')->select('status, attempts')->where('id', $outboxId)->get()->getRowArray();

        self::assertSame('pending', $outbox['status'], 'The row is still waiting: the retries happened.');
        self::assertSame(3, (int) $outbox['attempts'], 'Three drains, three failed attempts — the redelivery path was exercised.');
        self::assertSame(1, $this->countRows('analytics_events', ['event_name' => self::EVENT]), 'One event id, one analytics fact — never one per retry.');
    }
}
