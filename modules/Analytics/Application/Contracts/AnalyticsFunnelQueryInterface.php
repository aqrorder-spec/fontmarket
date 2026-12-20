<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Contracts;

use DateTimeImmutable;

/**
 * Funnel report read model (Phase-6 deliverable "Analytics funnel dan
 * report"; PRD §17 Phase 6 / §6.12 ANA).
 *
 * Any-scope by design: the ANALYTICS_READ gate lives in Presentation
 * (PRD §6.12 — finance/admin dashboards). The funnel is a sessionless
 * volume projection — conversion ratios are stage-volume ratios
 * (documented limitation; analytics rows carry no session key).
 *
 * @covers ANA-004
 */
interface AnalyticsFunnelQueryInterface
{
    /**
     * The canonical conversion-funnel step names, in order (PRD-silent
     * documented policy — the §6.12 chain a buyer walks: view → add to
     * cart → start checkout → pay → order fulfilled → download).
     *
     * @return list<string>
     */
    public function funnelSteps(): array;

    /**
     * Engagement side-stat (PRD KPI table: "Specimen interaction rate"):
     * the two names the interaction-rate ratio is computed from.
     *
     * @return array{0: string, 1: string}
     */
    public function engagementRatioNames(): array;

    /**
     * Funnel report rows inside the window.
     *
     * Shape: ['steps' => list<array{index, name, total, share_of_entry,
     * step_conversion}>, 'overall' => float, 'engagement' => float|null,
     * 'daily' => list<array{day, name, total}>] — the Application layer
     * computes the ratios; the Infrastructure read supplies raw grouped
     * totals only.
     *
     * @return array<string, mixed>
     */
    public function funnelReport(DateTimeImmutable $since): array;
}
