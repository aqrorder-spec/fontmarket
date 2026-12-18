<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Analytics;

use Modules\Analytics\Application\Recorder\AnalyticsRecorder;
use Modules\Analytics\Application\Recorder\DomainEventRecorder;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Tests\Support\Analytics\FailingAnalyticsEventRepository;
use Tests\Support\Analytics\InMemoryAnalyticsEventRepository;
use Tests\Support\Analytics\StubDomainEvent;
use Tests\Support\TestCase;

/**
 * Wildcard DomainEventRecorder (ANA-001): payload-key actor extraction
 * variants, NAME_MAP translation with provenance, kernel meta keys — and
 * the dispatcher-safety guarantee (Throwable never escapes).
 *
 * @covers ANA-001
 */
final class RecorderActorExtractionTest extends TestCase
{
    private InMemoryAnalyticsEventRepository $repository;

    private DomainEventRecorder $recorder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new InMemoryAnalyticsEventRepository();
        $this->recorder   = new DomainEventRecorder(new AnalyticsRecorder($this->repository));
    }

    public function testBuyerIdIsExtracted(): void
    {
        $this->recorder->recordDomainEvent(new StubDomainEvent('order.created', ['buyer_id' => 9, 'order_id' => 2]));

        self::assertSame(9, $this->firstEvent()->actorId);
    }

    public function testUserIdIsExtracted(): void
    {
        $this->recorder->recordDomainEvent(new StubDomainEvent('checkout.started', ['user_id' => 4]));

        self::assertSame(4, $this->firstEvent()->actorId);
    }

    public function testCreatorIdIsExtracted(): void
    {
        $this->recorder->recordDomainEvent(new StubDomainEvent('asset.uploaded', ['creator_id' => 7]));

        self::assertSame(7, $this->firstEvent()->actorId);
    }

    public function testActorIdKeyIsExtracted(): void
    {
        $this->recorder->recordDomainEvent(new StubDomainEvent('license.entitlement_granted', ['actor_id' => 2]));

        self::assertSame(2, $this->firstEvent()->actorId);
    }

    public function testFirstHitWinsWhenSeveralActorKeysExist(): void
    {
        $this->recorder->recordDomainEvent(new StubDomainEvent('order.paid', ['user_id' => 4, 'buyer_id' => 9]));

        self::assertSame(9, $this->firstEvent()->actorId, 'buyer_id is probed before user_id.');
    }

    public function testMissingActorKeysYieldNull(): void
    {
        $this->recorder->recordDomainEvent(new StubDomainEvent('catalog.search_performed', ['term_hash' => 'ab12']));

        self::assertNull($this->firstEvent()->actorId);
    }

    public function testDomainNameIsTranslatedAndProvenanceKept(): void
    {
        $this->recorder->recordDomainEvent(
            new StubDomainEvent('catalog.product_submitted_for_review', ['creator_id' => 7], 55),
        );

        $event = $this->firstEvent();

        self::assertSame('creator.product_submitted', $event->eventName);
        self::assertSame('Catalog', $event->sourceModule);
        self::assertSame(7, $event->actorId);
        self::assertSame(55, $event->payload['_aggregate_id']);
    }

    public function testPassthroughDomainNameCarriesSourceModuleAndMeta(): void
    {
        $this->recorder->recordDomainEvent(new StubDomainEvent('payment.failed', ['order_id' => 3], 77));

        $event = $this->firstEvent();

        self::assertSame('payment.failed', $event->eventName);
        self::assertSame('Payment', $event->sourceModule);
        self::assertSame(3, $event->payload['order_id']);
        self::assertSame(77, $event->payload['_aggregate_id']);
        self::assertArrayHasKey('_occurred_at', $event->payload);
        self::assertSame(1, $event->payload['_schema_version']);
    }

    public function testRecorderFailuresNeverBreakTheDispatcher(): void
    {
        $failing  = new FailingAnalyticsEventRepository();
        $recorder = new DomainEventRecorder(new AnalyticsRecorder($failing));

        // Swallowed inside recordDomainEvent (try/Throwable): no exception
        // may escape into the EventDispatcher wildcard loop.
        $recorder->recordDomainEvent(new StubDomainEvent('order.fulfilled', ['buyer_id' => 1]));

        self::assertSame(1, $failing->inserted, 'Insert was attempted exactly once.');
    }

    private function firstEvent(): AnalyticsEvent
    {
        $events = $this->repository->events();

        self::assertCount(1, $events);

        return $events[0];
    }
}
