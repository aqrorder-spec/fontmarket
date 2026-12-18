<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Analytics;

use Modules\Analytics\Application\Recorder\AnalyticsRecorder;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Tests\Support\Analytics\FailingAnalyticsEventRepository;
use Tests\Support\Analytics\InMemoryAnalyticsEventRepository;
use Tests\Support\TestCase;

/**
 * AnalyticsRecorder unit behavior (ANA-002): PII scrubbing of flagged
 * payload keys, correlation capture, row shape — and the best-effort
 * contract (any Throwable swallowed, no row written).
 *
 * @covers ANA-002
 */
final class AnalyticsRecorderTest extends TestCase
{
    private InMemoryAnalyticsEventRepository $repository;

    private AnalyticsRecorder $recorder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new InMemoryAnalyticsEventRepository();
        $this->recorder   = new AnalyticsRecorder($this->repository);
    }

    public function testFlaggedPayloadKeysAreStrippedBeforePersistence(): void
    {
        $this->recorder->record('catalog.product_viewed', 5, [
            'product_id'    => 12,
            'email'         => 'buyer@example.test',
            'user_email'    => 'buyer@example.test',
            'password'      => 'hunter2',
            'access_token'  => 'tok_1',
            'client_secret' => 'sec_1',
            'callback_url'  => 'https://example.test/hook',
            'note'          => 'kept',
        ]);

        $events = $this->repository->events();

        self::assertCount(1, $events);
        self::assertSame(
            ['product_id' => 12, 'note' => 'kept'],
            $events[0]->payload,
            'Keys matching /email|password|token|secret|url/i must be dropped.',
        );
    }

    public function testNestedPayloadsAreScrubbedRecursively(): void
    {
        $this->recorder->record('cart.item_added', 5, [
            'cart_id' => 3,
            'item'    => [
                'id'           => 9,
                'email'        => 'a@b.test',
                'download_url' => 'https://x.test/font.zip',
            ],
        ]);

        $payload = $this->firstEvent()->payload;

        self::assertSame(['cart_id' => 3, 'item' => ['id' => 9]], $payload);
    }

    public function testCorrelationIdIsCapturedAtRecordTime(): void
    {
        \Common\Log\CorrelationId::bind('req_unit_analytics');

        $this->recorder->record('payment.succeeded', 7, ['order_id' => 33]);

        self::assertSame('req_unit_analytics', $this->firstEvent()->correlationId);
    }

    public function testRowCarriesTheAnalyticsNameActorAndGeneratedCorrelation(): void
    {
        $this->recorder->record('checkout.started', 42, ['cart_id' => 3]);

        $event = $this->firstEvent();

        self::assertSame('checkout.started', $event->eventName);
        self::assertNull($event->sourceModule, 'Direct record() calls carry no provenance.');
        self::assertSame(42, $event->actorId);
        self::assertMatchesRegularExpression('/^req_/', (string) $event->correlationId);
        self::assertInstanceOf(\DateTimeImmutable::class, $event->occurredAt);
        self::assertInstanceOf(\DateTimeImmutable::class, $event->createdAt);
    }

    public function testRepositoryFailuresAreSwallowedAndNothingIsWritten(): void
    {
        $failing = new FailingAnalyticsEventRepository();

        $recorder = new AnalyticsRecorder($failing);

        // Best-effort: the Throwable never escaped the recorder
        // ('[analytics] record failed' was logged) and no row exists.
        $recorder->record('payment.failed', 1, ['order_id' => 1]);

        self::assertSame(1, $failing->inserted, 'Insert was attempted exactly once.');
        self::assertSame(0, $failing->countByName('payment.failed', new \DateTimeImmutable('2000-01-01')));
    }

    private function firstEvent(): AnalyticsEvent
    {
        $events = $this->repository->events();

        self::assertCount(1, $events);

        return $events[0];
    }
}
