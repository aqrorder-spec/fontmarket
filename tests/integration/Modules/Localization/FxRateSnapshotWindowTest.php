<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Localization;

use Modules\Localization\Application\Queries\ResolveFxRate;
use Modules\Localization\Domain\Entities\FxRateSnapshot;
use Modules\Localization\Domain\Exceptions\MissingFxRate;
use Modules\Localization\Domain\Exceptions\StaleFxRate;
use Modules\Localization\Domain\Exceptions\UnsupportedFxPair;
use Modules\Localization\Infrastructure\Repositories\DatabaseFxRateSnapshotRepository;
use Tests\Support\Localization\FixedClock;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * D06-BUILD-01 (DEC-022): the resolver's window semantics — the three
 * TYPED fail-closed refusals and the supersession order, on the real
 * migrated schema (SQLite lane; the engine-side evidence rides CI).
 *
 * @covers LOC-002 DEC-022
 */
final class FxRateSnapshotWindowTest extends TestCase
{
    private const NOW = '2027-01-02 12:00:00';

    private DatabaseFxRateSnapshotRepository $snapshots;

    protected function setUp(): void
    {
        parent::setUp();

        $this->snapshots = new DatabaseFxRateSnapshotRepository();

        Table::clear('fx_rate_snapshots');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Table::clear('fx_rate_snapshots');
    }

    public function testASnapshotInsideItsWindowResolves(): void
    {
        $this->append('admin-bi-midrate', 'USD', 'IDR', 157505000000000, '2027-01-01 00:00:00', null);

        $snapshot = $this->resolve();

        $this->assertSame(157505000000000, $snapshot->rateScaled);
        $this->assertSame('admin-bi-midrate', $snapshot->source);
    }

    public function testTheFreshestWindowOpenSupersedesAnOlderSnapshot(): void
    {
        $this->append('admin-bi-midrate', 'USD', 'IDR', 155000000000000, '2026-12-01 00:00:00', null);
        $this->append('admin-bi-midrate', 'USD', 'IDR', 157505000000000, '2027-01-02 06:00:00', null);

        $this->assertSame(157505000000000, $this->resolve()->rateScaled);
    }

    public function testAFutureWindowOpenIsNotYetResolvable(): void
    {
        // valid_from after NOW: the row exists but is not yet effective —
        // the resolver answers the typed missing refusal (fail-closed,
        // never the older rate silently... there is no older row here).
        $this->append('admin-bi-midrate', 'USD', 'IDR', 157505000000000, '2027-01-03 00:00:00', null);

        $this->expectException(MissingFxRate::class);

        $this->resolve();
    }

    public function testAnExpiredWindowAnswersTheTypedStaleRefusal(): void
    {
        $this->append('admin-bi-midrate', 'USD', 'IDR', 157505000000000, '2026-12-01 00:00:00', '2027-01-01 00:00:00');

        try {
            $this->resolve();
            $this->fail('The expired window must be refused.');
        } catch (StaleFxRate $stale) {
            $this->assertStringContainsString('expired at 2027-01-01 00:00:00', $stale->getMessage());
            $this->assertSame(1, $this->countRows(), 'The stale row stays — the append-only discipline (no UPDATE, no DELETE here).');
        }
    }

    public function testNoRowAtAllAnswersTheTypedMissingRefusal(): void
    {
        $this->expectException(MissingFxRate::class);

        $this->resolve();
    }

    public function testAPairOutsideTheClosedSetOrASelfPairIsRefusedBeforeAnyRead(): void
    {
        foreach (['EUR' => 'USD', 'USD' => 'USD'] as $base => $quote) {
            try {
                $this->resolve($base, $quote);
                $this->fail(sprintf('%s/%s must be refused.', $base, $quote));
            } catch (UnsupportedFxPair $refused) {
                $this->assertStringContainsString('unsupported', $refused->getMessage());
            }
        }

        $this->assertSame(0, $this->countRows());
    }

    private function resolve(string $base = 'USD', string $quote = 'IDR'): \Modules\Localization\Domain\Entities\FxRateSnapshot
    {
        $resolver = new ResolveFxRate($this->snapshots, new FixedClock(self::NOW));

        return $resolver->handle($base, $quote);
    }

    private ?int $recordedById = null;

    private function recordedBy(): int
    {
        if ($this->recordedById === null) {
            db()->table('users')->insert([
                'username' => 'fxw-' . substr(uniqid('', true), 0, 23),
            ]);
            $this->recordedById = (int) db()->insertID();
        }

        return $this->recordedById;
    }

    private function append(string $source, string $base, string $quote, int $rateScaled, string $validFrom, ?string $validUntil): void
    {
        $this->snapshots->add(new FxRateSnapshot(
            $source,
            $base,
            $quote,
            $rateScaled,
            $validFrom,
            $validUntil,
            $this->recordedBy(),
            '2026-12-01 00:00:00',
        ));
    }

    private function countRows(): int
    {
        return db()->table('fx_rate_snapshots')->countAllResults();
    }
}
