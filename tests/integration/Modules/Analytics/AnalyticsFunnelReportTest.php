<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Analytics;

use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use Modules\Analytics\Application\Queries\AnalyticsFunnelQuery;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Modules\Analytics\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * SQLite integration lane for the funnel read + report orchestration
 * (Phase-6 "Analytics funnel dan report"; ANA-004): grouped IN-list
 * totals, day-bucketed series, step/overall conversion arithmetic and
 * the specimen-interaction engagement ratio over seeded analytics_events
 * rows. Follows the AnalyticsRepositoryTest staging pattern (explicit
 * 1300 migration; rows regress per test).
 *
 * @covers ANA-004
 */
final class AnalyticsFunnelReportTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var bool
     */
    protected $migrate = false;

    /**
     * @var bool
     */
    protected $refresh = false;

    /**
     * @var string|null
     */
    protected $namespace = null;

    private ?CreateAnalyticsTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateAnalyticsTables();

        if (! \Tests\Support\Table::exists('analytics_events')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testFunnelReportComputesStepsRatiosAndEngagement(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();
        $query      = new AnalyticsFunnelQuery(DatabaseProvider::analyticsFunnelRead());

        // Volume-funnel fixtures: N rows per (name, day) — the volumes the
        // steps assert. Two days inside the window.
        $this->insertEvents($repository, 'catalog.product_viewed', '2026-12-01 10:00:00', null, 10);
        $this->insertEvents($repository, 'cart.item_added', '2026-12-01 11:00:00', 7, 5);
        $this->insertEvents($repository, 'checkout.started', '2026-12-02 12:00:00', 7, 4);
        $this->insertEvents($repository, 'payment.succeeded', '2026-12-02 13:00:00', 7, 2);
        $this->insertEvents($repository, 'order.fulfilled', '2026-12-02 14:00:00', 7, 2);
        $this->insertEvents($repository, 'delivery.download_succeeded', '2026-12-02 15:00:00', 7, 1);
        // Engagement numerator: 3 specimen interactions on the first day.
        $this->insertEvents($repository, 'catalog.specimen_interacted', '2026-12-01 12:00:00', 7, 3);
        // Outside the window (excluded) + non-funnel noise (ignored).
        $this->insertEvents($repository, 'catalog.product_viewed', '2025-11-01 10:00:00', null, 99);
        $this->insertEvents($repository, 'payment.failed', '2026-12-02 16:00:00', 7, 50);

        $report = $query->funnelReport(new DateTimeImmutable('2026-11-01 00:00:00'));

        self::assertSame(
            [
                'catalog.product_viewed',
                'cart.item_added',
                'checkout.started',
                'payment.succeeded',
                'order.fulfilled',
                'delivery.download_succeeded',
            ],
            $query->funnelSteps(),
        );

        $expectedTotals = [
            'catalog.product_viewed'      => 10,
            'cart.item_added'             => 5,
            'checkout.started'            => 4,
            'payment.succeeded'           => 2,
            'order.fulfilled'            => 2,
            'delivery.download_succeeded' => 1,
        ];
        $shares = [
            'catalog.product_viewed'      => 1.0,
            'cart.item_added'             => 0.5,
            'checkout.started'            => 0.4,
            'payment.succeeded'           => 0.2,
            'order.fulfilled'            => 0.2,
            'delivery.download_succeeded' => 0.1,
        ];
        $stepConversions = [
            'catalog.product_viewed'      => null,
            'cart.item_added'             => 0.5,
            'checkout.started'            => 0.8,
            'payment.succeeded'           => 0.5,
            'order.fulfilled'            => 1.0,
            'delivery.download_succeeded' => 0.5,
        ];

        foreach ($report['steps'] as $index => $step) {
            $name = $step['name'];

            self::assertSame($index + 1, $step['index']);
            self::assertSame($expectedTotals[$name], $step['total'], 'total: ' . $name);
            self::assertSame($shares[$name], $step['share_of_entry'], 'share of entry: ' . $name);

            if ($stepConversions[$name] === null) {
                self::assertNull($step['step_conversion'], 'step conversion: ' . $name);
            } else {
                self::assertSame($stepConversions[$name], $step['step_conversion'], 'step conversion: ' . $name);
            }
        }

        self::assertCount(6, $report['steps']);
        self::assertSame(0.1, $report['overall']);
        // Engagement: 3 specimen interactions over 10 product views.
        self::assertSame(0.3, $report['engagement']);
        self::assertSame(['interacted' => 3, 'viewed' => 10], $report['engagement_counts']);

        // Day series: in-window days only, per name.
        self::assertSame(['2026-12-01' => 10], $report['daily']['catalog.product_viewed']);
        self::assertSame(['2026-12-01' => 5], $report['daily']['cart.item_added']);
        self::assertSame(['2026-12-01' => 3], $report['daily']['catalog.specimen_interacted']);
        self::assertSame(['2026-12-02' => 4], $report['daily']['checkout.started']);
        self::assertSame(['2026-12-02' => 2], $report['daily']['payment.succeeded']);
        self::assertSame(['2026-12-02' => 2], $report['daily']['order.fulfilled']);
        self::assertSame(['2026-12-02' => 1], $report['daily']['delivery.download_succeeded']);
    }

    public function testFunnelReportOnEmptyTableIsZeroedNotFatal(): void
    {
        $query = new AnalyticsFunnelQuery(DatabaseProvider::analyticsFunnelRead());

        $report = $query->funnelReport(new DateTimeImmutable('2026-11-01 00:00:00'));

        foreach ($report['steps'] as $step) {
            self::assertSame(0, $step['total']);
            self::assertSame(0.0, $step['share_of_entry']);
            self::assertNull($step['step_conversion']);
        }

        self::assertSame(0.0, $report['overall']);
        self::assertNull($report['engagement']);
        self::assertSame(['interacted' => 0, 'viewed' => 0], $report['engagement_counts']);
        self::assertSame([], $report['daily']);
    }

    public function testFunnelReadTotalsAndDailyBoundaries(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();
        $reads      = DatabaseProvider::analyticsFunnelRead();

        $this->insertEvents($repository, 'cart.item_added', '2026-12-01 10:00:00', 7, 2);
        $this->insertEvents($repository, 'cart.item_added', '2026-12-02 10:00:00', 7, 3);
        $this->insertEvents($repository, 'checkout.started', '2026-12-02 11:00:00', 7, 1);
        $this->insertEvents($repository, 'cart.item_added', '2025-11-01 10:00:00', 7, 40); // before window

        $since = new DateTimeImmutable('2026-11-01 00:00:00');

        $totals = $reads->totalsForNames(['cart.item_added', 'checkout.started'], $since);

        self::assertSame(
            [
                ['event_name' => 'cart.item_added', 'total' => 5],
                ['event_name' => 'checkout.started', 'total' => 1],
            ],
            $totals,
        );

        self::assertSame([], $reads->totalsForNames([], $since), 'Empty name list never issues IN ().');

        $daily = $reads->dailyTotalsForNames(['cart.item_added'], $since);

        self::assertSame(
            [
                ['day' => '2026-12-01', 'event_name' => 'cart.item_added', 'total' => 2],
                ['day' => '2026-12-02', 'event_name' => 'cart.item_added', 'total' => 3],
            ],
            $daily,
        );

        self::assertSame([], $reads->dailyTotalsForNames([], $since));
    }

    /**
     * @param array<string, mixed> $payload
     */
    /**
     * PM-RIDER-01 (PM-AUD-04 PM4-ANA-02, 2026-12-30) — the evidence lane
     * (the audit's own third option: "a lane that proves which"): one
     * granted download emits `delivery.download_requested` AND
     * `delivery.download_succeeded` in the SAME grant transaction
     * (RequestDownload :252/:261), so the two names count IDENTICALLY and
     * the funnel's last step measures GRANTS ISSUED, never delivered
     * bytes (RedeemGrant writes an audit row only). requested ≡ succeeded
     * by construction — the step ratio is 100% by construction.
     *
     * The §6.12 owner reading (rename the step to what it measures vs
     * emit completion at redeem) stays OPEN in the DEC register — this
     * lane pins the CURRENT semantics without deciding it.
     */
    public function testTheFunnelSucceededStepEqualsTheRequestedCountByConstruction(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();
        $query      = new AnalyticsFunnelQuery(DatabaseProvider::analyticsFunnelRead());

        // One grant: BOTH events ride RequestDownload's transaction.
        $this->insertEvents($repository, 'delivery.download_requested', '2026-12-02 16:00:00', 7, 1);
        $this->insertEvents($repository, 'delivery.download_succeeded', '2026-12-02 16:00:00', 7, 1);

        $report = $query->funnelReport(new DateTimeImmutable('2026-11-01 00:00:00'));

        // The last funnel step's total: the granted pair's count.
        $lastStep = $report['steps'][count($report['steps']) - 1];

        self::assertSame('delivery.download_succeeded', $lastStep['name']);
        self::assertSame(1, $lastStep['total'], 'PM4-ANA-02: the funnel last step counts GRANTS ISSUED (the two events share one grant transaction).');
        self::assertSame(
            1,
            $repository->countByName('delivery.download_requested', new DateTimeImmutable('2026-11-01 00:00:00')),
            'The requested count is identical by construction — the pair rides ONE grant transaction, so requested ≡ succeeded.',
        );
    }

    private function insertEvents(
        AnalyticsEventRepositoryInterface $repository,
        string $name,
        string $occurredAt,
        ?int $actorId,
        int $times,
    ): void {
        for ($i = 0; $i < $times; $i++) {
            $repository->insert(new AnalyticsEvent(
                null,
                $name,
                'Test',
                new DateTimeImmutable($occurredAt),
                $actorId,
                null,
                ['seq' => $i],
                new DateTimeImmutable('2026-12-21 00:00:00'),
            ));
        }
    }
}
