<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Common\Events\EventDispatcher;
use Common\Time\SystemClock;
use Modules\Notification\Application\Commands\DispatchEmailNotification;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Infrastructure\OrderRecipientProvider;
use Modules\Notification\Infrastructure\Repositories\NotificationAttemptRepository;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use Modules\Notification\Infrastructure\Repositories\NotificationTemplateRepository;
use Modules\Notification\Infrastructure\UserQueryProvider;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;
use Tests\Support\Notification\SpyEmail;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-NOT-02): the at-least-once outbox discipline
 * on the REAL engine — one sent email across redeliveries, and a stale
 * drain's terminal write fenced out by its own lease.
 *
 * Lane (a): a staged `order.created` row with the REAL email handler
 * (real repositories, real Identity user query, spy transport) drains
 * twice — the first pass sends exactly one email and marks the row
 * processed; the second pass (the at-least-once re-scan) sends NOTHING
 * (no due row, and the dedupe gate behind it anyway).
 *
 * Lane (b): a row claimed under lease L1 whose lease elapses, re-claimed
 * under L2 — the STALE drain's markProcessed/reschedule under L1 move
 * NOTHING on MySQL (the fenced conditional writes the unit lane pins,
 * proven on the real driver).
 *
 * @covers PM5-NOT-02
 */
final class OutboxRedeliveryMySqlTest extends MysqlConcurrencyTestCase
{
    private const EMAIL_EVENT = 'order.created';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoDrainsOverOneSentRowSendOnce(): void
    {
        $buyerId = $this->stageBuyer();
        $clock   = new SystemClock();

        $events   = new OutboxEventRepository(db(), $clock);
        $attempts = new NotificationAttemptRepository(db(), $clock);

        $outboxId = $events->insert(new OutboxEvent(
            null,
            'OE-PM5-N02-' . substr(bin2hex(random_bytes(6)), 0, 12),
            self::EMAIL_EVENT,
            '1',
            $clock->nowString(),
            'Order',
            1,
            ['buyer_id' => $buyerId, 'order_id' => 1],
        ));

        $spy = new SpyEmail();

        // The REAL handler: production repositories, the real Identity
        // user query, only the transport is the spy.
        $handler = new DispatchEmailNotification(
            new NotificationTemplateRepository(db(), $clock),
            $attempts,
            UserQueryProvider::userQuery(),
            $spy,
            $clock,
            new OrderRecipientProvider(),
        );

        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe(self::EMAIL_EVENT, $handler->handle(...));

        $processor = new OutboxProcessor($events, $dispatcher, $clock);

        // First drain: publishes, sends ONE email, marks processed.
        $published = $processor->process(10);

        self::assertSame(1, $published);
        self::assertCount(1, $spy->sent, 'the first drain sends exactly one email.');

        $row = db()->table('outbox_events')->select('status')->where('id', $outboxId)->get()->getRowArray();
        self::assertSame('processed', $row['status']);

        // Second drain (the at-least-once re-scan): the row is terminal —
        // nothing due, nothing re-sent, no second attempt row.
        $second = $processor->process(10);

        self::assertSame(0, $second, 'a processed row is never re-scanned.');
        self::assertCount(1, $spy->sent, 'one email in total across both drains.');
        self::assertSame(
            1,
            $this->countRows('notification_attempts', ['outbox_event_id' => $outboxId, 'status' => 'sent']),
            'one sent attempt in total — the dedupe gate holds on the real engine.',
        );
    }

    public function testAStaleLeaseCannotResurrectAProcessedRow(): void
    {
        $clock  = new SystemClock();
        $events = new OutboxEventRepository(db(), $clock);

        $outboxId = $events->insert(new OutboxEvent(
            null,
            'OE-PM5-N02F-' . substr(bin2hex(random_bytes(6)), 0, 12),
            self::EMAIL_EVENT,
            '1',
            $clock->nowString(),
            'Order',
            1,
            ['buyer_id' => 1, 'order_id' => 1],
        ));

        // Drain A claims under lease L1 (now + 300 s).
        $t0 = $clock->now();
        $l1 = $t0->modify('+300 seconds');
        self::assertTrue($events->claim($outboxId, $t0, $l1));

        // The drain runs slower than its lease; the lease elapses; drain B
        // re-claims the row under L2.
        $t1 = $t0->modify('+301 seconds');
        $l2 = $t1->modify('+300 seconds');
        self::assertTrue($events->claim($outboxId, $t1, $l2));

        // The stale drain (A) now attempts its terminal writes under the
        // EXPIRED lease L1: both fenced writes move nothing, and the row
        // stays owned by drain B.
        self::assertFalse($events->markProcessed($outboxId, $l1));

        $row = db()->table('outbox_events')->select('status, next_attempt_at')->where('id', $outboxId)->get()->getRowArray();
        self::assertSame('processing', $row['status'], 'the stale drain fenced out — the row stays under the NEW claim.');
        self::assertSame($l2->format('Y-m-d H:i:s'), (string) $row['next_attempt_at']);

        self::assertFalse($events->reschedule(
            $outboxId,
            1,
            $t1->modify('+2 seconds'),
            'stale drain attempted a reschedule',
            $l1,
        ));

        $row = db()->table('outbox_events')->select('status, attempts, next_attempt_at')->where('id', $outboxId)->get()->getRowArray();
        self::assertSame('processing', $row['status'], 'the stale reschedule cannot resurrect the row to pending.');
        // PM-RIDER-03 (PM5-NOT-04): attempts now advances IN THE CLAIM —
        // both drains' claims consumed budget; the stale reschedule still
        // moved nothing (status + lease asserted around this).
        self::assertSame('2', (string) $row['attempts']);
        self::assertSame($l2->format('Y-m-d H:i:s'), (string) $row['next_attempt_at']);
    }

    /**
     * A real Shield user with an email identity (the buyer the email
     * resolves through the real Identity user query).
     */
    private function stageBuyer(): int
    {
        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'pm5n02_' . $suffix,
            'email'    => 'pm5n02_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
    }
}
