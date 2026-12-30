<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Notification;

use Common\Events\EventDispatcher;
use Modules\Identity\Infrastructure\ShieldUserRepository;
use Modules\Notification\Application\Commands\DispatchEmailNotification;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Config\Services as NotificationServices;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Infrastructure\DatabaseProvider;
use Modules\Notification\Infrastructure\OrderRecipientProvider;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use Modules\Notification\Infrastructure\UserQueryProvider;
use Modules\Order\Domain\Events\OrderCreated;
use ReflectionProperty;
use Tests\Support\Notification\FixedClock;
use Tests\Support\Notification\SpyEmail;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM-RIDER-01 (PM-AUD-05 finding PM5-NOT-05, 2026-12-30): the email
 * dispatch PRODUCTION wiring — `Notification\Config\Services::register()`'s
 * per-MAP-name subscribe loop on `service('eventDispatcher')` — had NO
 * lane. The audit's mutation probe proved it (the full Tests suite stayed
 * GREEN with the subscribe loop removed); PM5-REM-01's
 * TemplateRecipientReachabilityTest calls the handler DIRECTLY, and the
 * Finance/Analytics wiring lanes (PM6-FIN-01, PM4-COV-01) cover THEIR OWN
 * subscriptions, never the email loop — the last untested wiring in the
 * platform.
 *
 * This lane drives the whole path on the real schema: the production
 * register() on a dispatcher of this lane's own, one real `order.created`
 * outbox row through the REAL OutboxProcessor → the subscribed email
 * handler → the recipient resolved from the REAL payload/user query →
 * `send()` EXACTLY ONCE (the transport stubbed at the SINK — a SpyEmail
 * swapped into the module registry's resolved handler; every other link
 * is the production wiring) → the `notification_attempts` 'sent' row →
 * the outbox row 'processed'.
 *
 * With the subscribe loop removed this lane is RED — that is its
 * acceptance (the mutation probe re-run at GREEN, recorded in the batch
 * closure).
 *
 * @covers PM5-NOT-05 NOT-001
 */
final class NotificationEmailWiringTest extends TestCase
{
    private const ORDER_ID = 1172;

    /** The buyer staged through the REAL Shield seam (users + auth_identities exactly as registration creates them). */
    private int $buyerId;

    private static bool $modulesRegistered = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$modulesRegistered) {
            \Config\Services::registerModules();
            self::$modulesRegistered = true;
        }

        if (! Table::exists('outbox_events')) {
            (new CreateNotificationTables())->up();
        }

        $this->buyerId = (new ShieldUserRepository())->createUser(
            'rider-not05-buyer@example.test',
            'ridernot05buyer',
            'rider-not05-password',
        );
    }

    protected function tearDown(): void
    {
        // FK-safe order: attempts are children of outbox rows; the Shield
        // identity rows are children of the users row.
        Table::clear('notification_attempts');
        Table::clear('outbox_events');
        Table::clear('auth_identities');
        Table::clear('users');

        parent::tearDown();
    }

    public function testTheRegisteredEmailWiringTurnsOneOrderCreatedOutboxRowIntoExactlyOneEmail(): void
    {
        $spy = new SpyEmail();

        // The dispatcher AND the module's static registry are this lane's
        // own (the AnalyticsWildcardWiringTest / SettlementWiringTest
        // recipe): register() subscribes the email handler on whichever
        // dispatcher service('eventDispatcher') resolves HERE, and the
        // registry's shared 'dispatchEmailNotification' is swapped for the
        // SAME real handler with only the transport stubbed at the SINK.
        // Both restored in finally: the shared dispatcher keeps serving
        // every later test.
        $original  = service('eventDispatcher');
        $lane      = new EventDispatcher();
        $factories = new ReflectionProperty(NotificationServices::class, 'factories');
        $shared    = new ReflectionProperty(NotificationServices::class, 'shared');

        $factoriesBefore = $factories->getValue();
        $sharedBefore    = $shared->getValue();

        \Config\Services::injectMock('eventDispatcher', $lane);

        try {
            $factories->setValue(null, []);
            $shared->setValue(null, []);

            NotificationServices::register();

            self::assertSame($lane, service('eventDispatcher'), 'The wiring subscribed on THIS lane dispatcher.');

            // The SINK-stubbed handler: the DatabaseProvider::dispatchEmailNotification()
            // recipe with ONE swap — SpyEmail instead of CiEmailSender.
            $shared->setValue(null, [
                'dispatchEmailNotification' => new DispatchEmailNotification(
                    DatabaseProvider::notificationTemplateRepository(),
                    DatabaseProvider::notificationAttemptRepository(),
                    UserQueryProvider::userQuery(),
                    $spy,
                    service('clock'),
                    new OrderRecipientProvider(),
                ),
            ]);

            $clock  = new FixedClock();
            $events = new OutboxEventRepository(db(), $clock);

            $outboxId = $events->insert(new \Modules\Notification\Domain\Entities\OutboxEvent(
                null,
                'OE-RIDER-NOT05-1',
                'order.created',
                (string) self::ORDER_ID,
                $clock->nowString(),
                'Order',
                1,
                (new OrderCreated(
                    self::ORDER_ID,
                    $this->buyerId,
                    'USD',
                    12500,
                    new \DateTimeImmutable('2026-12-30 09:00:00'),
                ))->payload(),
            ));

            self::assertSame(1, (new OutboxProcessor($events, $lane, $clock))->process(10), 'The order.created row dispatched through the REGISTERED email subscription.');

            self::assertCount(1, $spy->sent, 'PM5-NOT-05: the production wiring sends EXACTLY one email for the row.');
            self::assertSame(
                'rider-not05-buyer@example.test',
                $spy->sent[0]['to'],
                'The recipient resolved from the real payload/user query.',
            );
            self::assertSame('Notification: order.created', $spy->sent[0]['subject']);
            self::assertStringContainsString('email.order_receipt', $spy->sent[0]['body'], 'The neutral fallback rendered for the mapped template key.');

            $attempt = db()->table('notification_attempts')
                ->where('outbox_event_id', $outboxId)
                ->get()
                ->getRowArray();

            self::assertNotNull($attempt, 'The delivery attempt is recorded through the real attempt repository.');
            self::assertSame('sent', $attempt['status']);
            self::assertSame('email.order_receipt', $attempt['template_key']);

            $row = db()->table('outbox_events')->where('id', $outboxId)->get()->getRowArray();

            self::assertSame('processed', $row['status'], 'The outbox row completed through the full wiring.');
        } finally {
            $factories->setValue(null, $factoriesBefore);
            $shared->setValue(null, $sharedBefore);
            \Config\Services::injectMock('eventDispatcher', $original);
        }
    }
}
