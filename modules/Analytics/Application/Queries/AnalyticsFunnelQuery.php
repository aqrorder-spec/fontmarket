<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Queries;

use DateTimeImmutable;
use Modules\Analytics\Application\Contracts\AnalyticsFunnelQueryInterface;
use Modules\Analytics\Domain\Contracts\AnalyticsFunnelReadInterface;

/**
 * Funnel report orchestrator (Phase-6 funnel/report; ANA-004 family).
 *
 * ERN-5 posture kept: this Application query class issues NO SQL of its
 * own — every grouped read goes through the Infrastructure read
 * repository contract (AnalyticsFunnelReadInterface); the class only
 * orchestrates step order, conversion arithmetic and row shaping.
 *
 * Funnel semantics (PRD-silent documented policy, session-8 ledger row):
 * a SESSIONLESS volume funnel — analytics_events rows carry actor_id +
 * correlation_id but no session key, so the honest projection is the
 * stage-volume chain: each step's share of the ENTRY step and the
 * step-to-step ratio. Stage volumes never decrease monotonically (an
 * admin can start checkout without a recorded cart add) — the report
 * renders what the rows say, ratios may exceed 100% and are NOT clamped;
 * that is the documented consequence of volume-based (not
 * per-visitor-cohort) counting.
 *
 * Uncached by the same session-7 documented policy as the dashboard:
 * the wildcard recorder writes on every published event, so per-event
 * invalidation would thrash; a TTL-only policy is the future seam.
 *
 * @covers ANA-004
 */
final class AnalyticsFunnelQuery implements AnalyticsFunnelQueryInterface
{
    /**
     * Canonical conversion-funnel steps (§6.12 names, buyer-walk order).
     */
    private const FUNNEL_STEPS = [
        'catalog.product_viewed',
        'cart.item_added',
        'checkout.started',
        'payment.succeeded',
        'order.fulfilled',
        'delivery.download_succeeded',
    ];

    /**
     * Engagement side-stat (PRD KPI "Specimen interaction rate"):
     * specimen_interacted volume over product_viewed volume.
     */
    private const ENGAGEMENT_NUMERATOR   = 'catalog.specimen_interacted';
    private const ENGAGEMENT_DENOMINATOR = 'catalog.product_viewed';

    public function __construct(
        private readonly AnalyticsFunnelReadInterface $reads,
    ) {
    }

    /**
     * @return list<string>
     */
    public function funnelSteps(): array
    {
        return self::FUNNEL_STEPS;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function engagementRatioNames(): array
    {
        return [self::ENGAGEMENT_NUMERATOR, self::ENGAGEMENT_DENOMINATOR];
    }

    /**
     * @return array<string, mixed>
     */
    public function funnelReport(DateTimeImmutable $since): array
    {
        $reportNames = array_values(array_unique(array_merge(
            self::FUNNEL_STEPS,
            [self::ENGAGEMENT_NUMERATOR],
        )));

        $raw     = $this->reads->totalsForNames($reportNames, $since);
        $totals = [];

        foreach ($raw as $row) {
            $totals[(string) $row['event_name']] = (int) $row['total'];
        }

        $entryTotal = $totals[self::FUNNEL_STEPS[0]] ?? 0;

        $steps = [];
        $previousTotal = null;

        foreach (self::FUNNEL_STEPS as $index => $name) {
            $total = $totals[$name] ?? 0;

            $steps[] = [
                'index'            => $index + 1,
                'name'             => $name,
                'total'            => $total,
                'share_of_entry'   => $entryTotal > 0 ? round($total / $entryTotal, 4) : 0.0,
                'step_conversion'  => $previousTotal !== null && $previousTotal > 0
                    ? round($total / $previousTotal, 4)
                    : null,
            ];

            $previousTotal = $total;
        }

        $overall = 0.0;

        if ($entryTotal > 0) {
            $lastTotal = $totals[self::FUNNEL_STEPS[count(self::FUNNEL_STEPS) - 1]] ?? 0;
            $overall   = round($lastTotal / $entryTotal, 4);
        }

        $engagementNumerator   = $totals[self::ENGAGEMENT_NUMERATOR] ?? 0;
        $engagementDenominator = $totals[self::ENGAGEMENT_DENOMINATOR] ?? 0;

        $daily = $this->reads->dailyTotalsForNames($reportNames, $since);
        $dailyByName = [];

        foreach ($daily as $row) {
            $dailyByName[(string) $row['event_name']][(string) $row['day']] = (int) $row['total'];
        }

        return [
            'steps' => $steps,
            'overall' => $overall,
            'engagement' => $engagementDenominator > 0
                ? round($engagementNumerator / $engagementDenominator, 4)
                : null,
            'engagement_counts' => [
                'interacted'  => $engagementNumerator,
                'viewed'      => $engagementDenominator,
            ],
            'daily' => $dailyByName,
        ];
    }
}
