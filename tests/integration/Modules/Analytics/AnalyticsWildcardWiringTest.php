<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Analytics;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Events\EventDispatcher;
use Modules\Analytics\Config\Services as AnalyticsServices;
use Modules\Analytics\Database\Migrations\AddAnalyticsEventId;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use ReflectionProperty;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-COV-01 a, 2026-12-28): the wildcard
 * wiring — the ONLY path by which 10 of the 14 PRD §6.12 minimum events
 * reach analytics_events — had ZERO tests. The PM-AUD-04 mutation probe
 * PROVED it: with the subscribeToAll block removed the entire Tests suite
 * stayed green (2186 / 9813 / 50 skipped — identical to the baseline).
 *
 * This lane drives the whole replay path on the real schema: the
 * production wiring (Analytics\Config\Services::register — the method
 * app/Config/Events.php reaches through registerModules at pre_system) on
 * a dispatcher of this lane's own, one outbox row through the REAL
 * OutboxProcessor → exactly ONE analytics row, mapped through NAME_MAP,
 * carrying the outbox event id. With the wiring removed this lane is RED
 * — that is its acceptance (the mutation probe re-run at GREEN).
 *
 * @covers PM4-COV-01 PM4-ANA-01
 */
final class AnalyticsWildcardWiringTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    public function testTheRegisteredWildcardSinkTurnsOneOutboxRowIntoOneAnalyticsRow(): void
    {
        if (! Table::exists('notification_attempts')) {
            (new CreateNotificationTables())->up();
        }

        if (! Table::exists('analytics_events')) {
            (new CreateAnalyticsTables())->up();
        }

        (new AddAnalyticsEventId())->up();

        // The dispatcher AND the module's static registry are this lane's own.
        // register() is idempotent per process (PM4-ANA-05), so a registry an
        // earlier test in the same process already filled would turn the real
        // wiring into a no-op here — this lane passed in isolation and failed
        // in the full suite until it cold-started the registry. Both restored
        // in finally: the shared dispatcher keeps serving every later test.
        $original  = service('eventDispatcher');
        $lane      = new EventDispatcher();
        $factories = new ReflectionProperty(AnalyticsServices::class, 'factories');
        $shared    = new ReflectionProperty(AnalyticsServices::class, 'shared');

        $factoriesBefore = $factories->getValue();
        $sharedBefore    = $shared->getValue();

        \Config\Services::injectMock('eventDispatcher', $lane);

        try {
            $factories->setValue(null, []);
            $shared->setValue(null, []);

            AnalyticsServices::register();

            self::assertSame($lane, service('eventDispatcher'));

            $clock  = new \Tests\Support\Notification\FixedClock();
            $events = new OutboxEventRepository(db(), $clock);

            $events->insert(new OutboxEvent(
                null,
                'OE-wiring-1',
                'delivery.download_completed',
                '1',
                $clock->nowString(),
                'Delivery',
                1,
                ['buyer_id' => 42, 'delivery_mode' => 'proxy'],
            ));

            self::assertSame(1, (new OutboxProcessor($events, $lane, $clock))->process(10), 'The row replays to the registered subscribers.');

            $rows = db()->table('analytics_events')->get()->getResultArray();

            self::assertCount(1, $rows, 'One outbox row, one analytics row — the wildcard sink is wired.');
            self::assertSame('delivery.download_succeeded', $rows[0]['event_name'], 'NAME_MAP translation rides the replay path, not only the pure function.');
            self::assertSame(42, (int) $rows[0]['actor_id'], 'The actor is extracted from the payload.');
            self::assertSame('OE-wiring-1', $rows[0]['event_id'] ?? null, 'The fact carries its outbox event id.');
        } finally {
            $factories->setValue(null, $factoriesBefore);
            $shared->setValue(null, $sharedBefore);
            \Config\Services::injectMock('eventDispatcher', $original);
            Table::clear('analytics_events');
            Table::clear('outbox_events');
        }
    }
}
