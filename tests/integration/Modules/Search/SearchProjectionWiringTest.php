<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Search;

use Common\Events\EventDispatcher;
use Modules\Catalog\Domain\Events\ProductPublished;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use Modules\Search\Config\Services as SearchServices;
use ReflectionProperty;
use Tests\Support\Notification\FixedClock;
use Tests\Support\Search\InMemorySearchAdapter;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * WO Phase 3 (2026-12-30, §6.2 "Production wiring proof is mandatory"): the
 * Search projection's PRODUCTION wiring — `Search\Config\Services::register()`'s
 * `service('eventDispatcher')->subscribe('catalog.product_published', …)` —
 * was the ONE production subscription without a lane (the other five: the
 * ledger's Settlement + RefundAdjustment, the email handler, the Analytics
 * wildcard sink). The handler swallows Throwable and the real adapter's
 * refreshProjection() is a documented no-op marker, so its effect is
 * unobservable through persisted state — the only honest proof is that the
 * REGISTERED handler reaches the adapter.
 *
 * This lane drives the whole path: the production wiring on a dispatcher of
 * this lane's own, one real 'catalog.product_published' outbox row through
 * the REAL OutboxProcessor, the adapter seam swapped for the recording
 * InMemorySearchAdapter (the transport stubbed at the SINK only — the
 * NotificationEmailWiringTest recipe). With the subscribe() removed this lane
 * is RED (spy count 0) — that is its acceptance.
 *
 * @covers SRC-001
 */
final class SearchProjectionWiringTest extends TestCase
{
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

        if (! Table::exists('notification_attempts')) {
            (new CreateNotificationTables())->up();
        }
    }

    protected function tearDown(): void
    {
        Table::clear('outbox_events');
        Table::clear('notification_attempts');

        parent::tearDown();
    }

    public function testTheRegisteredProjectionWiringTurnsOneProductPublishedOutboxRowIntoOneAdapterRefresh(): void
    {
        $productId = 4701;

        // The dispatcher AND the module's static registry are this lane's
        // own (the SettlementWiringTest recipe): register() is idempotent per
        // process, so a registry an earlier test already filled would turn
        // the real wiring into a no-op here — cold-start it. Both restored
        // in finally: the shared dispatcher keeps serving every later test.
        $original  = service('eventDispatcher');
        $lane      = new EventDispatcher();
        $spy       = new InMemorySearchAdapter();
        $factories = new ReflectionProperty(SearchServices::class, 'factories');
        $shared    = new ReflectionProperty(SearchServices::class, 'shared');

        $factoriesBefore = $factories->getValue();
        $sharedBefore    = $shared->getValue();

        \Config\Services::injectMock('eventDispatcher', $lane);

        try {
            $factories->setValue(null, []);
            $shared->setValue(null, []);

            SearchServices::register();

            self::assertSame($lane, service('eventDispatcher'), 'The wiring subscribed on THIS lane dispatcher.');

            // The adapter seam only: the handler, the wiring and the
            // processor stay REAL.
            $shared->setValue(null, ['searchAdapter' => $spy]);

            $clock  = new FixedClock();
            $events = new OutboxEventRepository(db(), $clock);

            $events->insert(new \Modules\Notification\Domain\Entities\OutboxEvent(
                null,
                'OE-WO3-SEARCH-1',
                'catalog.product_published',
                (string) $productId,
                $clock->nowString(),
                'Catalog',
                1,
                (new ProductPublished($productId, 4801, 1))->payload(),
            ));

            self::assertSame(1, (new OutboxProcessor($events, $lane, $clock))->process(10), 'The product_published row dispatched and was marked processed.');

            self::assertSame([$productId], $spy->refreshedProductIds, 'WO Phase 3: the REGISTERED projection handler reached the adapter exactly once for the published product.');
        } finally {
            $factories->setValue(null, $factoriesBefore);
            $shared->setValue(null, $sharedBefore);
            \Config\Services::injectMock('eventDispatcher', $original);
        }
    }
}
