<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Analytics;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Analytics\Application\Commands\PruneAnalytics;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Tests\Support\Analytics\FixedClock;
use Tests\Support\Analytics\InMemoryAnalyticsEventRepository;
use Tests\Support\TestCase;

/**
 * Retention prune (ANA-005): only rows strictly older than the retention
 * cutoff are deleted (the boundary row survives); the run is idempotent
 * and batched; the clock is injected for determinism.
 *
 * @covers ANA-005
 */
final class PruneAnalyticsTest extends TestCase
{
    private const NOW = '2026-12-18 12:00:00';

    private InMemoryAnalyticsEventRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new InMemoryAnalyticsEventRepository();
    }

    public function testDeletesOnlyRowsOlderThanTheRetentionWindow(): void
    {
        // NOW - 365d = 2025-12-18 12:00:00 (cutoff).
        $this->insertAt('2025-11-01 00:00:00', 'payment.succeeded'); // older → deleted
        $this->insertAt('2025-12-18 12:00:00', 'payment.succeeded'); // boundary → kept
        $this->insertAt('2026-02-20 00:00:00', 'payment.succeeded'); // young → kept

        $deleted = $this->prune()->handle();

        self::assertSame(1, $deleted);
        self::assertSame(2, $this->repository->eventCount());
    }

    public function testPruneIsIdempotent(): void
    {
        $this->insertAt('2025-01-01 00:00:00', 'order.fulfilled');

        self::assertSame(1, $this->prune()->handle());
        self::assertSame(0, $this->prune()->handle());
        self::assertSame(0, $this->repository->eventCount());
    }

    public function testPruneIsBatchedAndDeletesEverythingPastCutoff(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->insertAt('2025-06-01 00:00:00', 'catalog.search_performed');
        }

        $prune = new PruneAnalytics($this->repository, $this->fixedNow(), 2);

        self::assertSame(5, $prune->handle());
        self::assertSame(0, $this->repository->eventCount());
    }

    public function testEmptyTablePrunesToZero(): void
    {
        self::assertSame(0, $this->prune()->handle());
    }

    public function testInvalidBatchSizeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PruneAnalytics($this->repository, $this->fixedNow(), 0);
    }

    private function prune(): PruneAnalytics
    {
        return new PruneAnalytics($this->repository, $this->fixedNow());
    }

    private function fixedNow(): DateTimeImmutable
    {
        return FixedClock::at(self::NOW)->now();
    }

    private function insertAt(string $occurredAt, string $name): void
    {
        $at = new DateTimeImmutable($occurredAt);

        $this->repository->insert(new AnalyticsEvent(null, $name, 'Test', $at, null, 'req_prune', [], $at));
    }
}
