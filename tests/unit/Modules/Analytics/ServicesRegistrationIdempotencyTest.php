<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Analytics;

use Common\Events\EventDispatcher;
use Modules\Analytics\Application\Recorder\AnalyticsRecorder;
use Modules\Analytics\Application\Recorder\DomainEventRecorder;
use Modules\Analytics\Config\Services as AnalyticsServices;
use ReflectionProperty;
use Tests\Support\Analytics\InMemoryAnalyticsEventRepository;
use Tests\Support\Analytics\StubDomainEvent;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ANA-05, 2026-12-28): register() appended
 * the wildcard sink UNCONDITIONALLY — EventDispatcher::$wildcard is a plain
 * list, register() is public, and app/Config/Services::registerModules()
 * calls it unguarded (the only guard, ensureRegistered(), sits on the
 * ACCESSOR path). A second boot doubled every analytics row silently. The
 * docblock already claimed the guarantee; now the method honours it: a
 * second register() must not subscribe a second wildcard handler.
 *
 * The dispatcher and the module's static registry are this lane's own and
 * are restored in finally — no later test sees the swap.
 *
 * @covers PM4-ANA-05
 */
final class ServicesRegistrationIdempotencyTest extends TestCase
{
    public function testASecondRegistrationDoesNotDoubleTheWildcardSink(): void
    {
        $original = service('eventDispatcher');
        $lane     = new EventDispatcher();

        \Config\Services::injectMock('eventDispatcher', $lane);

        $factories = (new ReflectionProperty(AnalyticsServices::class, 'factories'));
        $shared    = (new ReflectionProperty(AnalyticsServices::class, 'shared'));

        $factoriesBefore = $factories->getValue();
        $sharedBefore    = $shared->getValue();

        try {
            // A cold module registry: the real register() path, twice.
            $factories->setValue(null, []);
            $shared->setValue(null, []);

            AnalyticsServices::register();
            AnalyticsServices::register();

            // The wildcard resolves the recorder through the module's shared
            // registry — hand it a sink this lane can count.
            $sink = new InMemoryAnalyticsEventRepository();

            $shared->setValue(null, ['domainEventRecorder' => new DomainEventRecorder(new AnalyticsRecorder($sink))]);

            $lane->dispatch(new StubDomainEvent('catalog.product_published', ['product_id' => 7]));

            self::assertSame(1, $sink->eventCount(), 'One event, one analytics row: the second register() must not subscribe a second wildcard handler.');
        } finally {
            $factories->setValue(null, $factoriesBefore);
            $shared->setValue(null, $sharedBefore);
            \Config\Services::injectMock('eventDispatcher', $original);
        }
    }
}
