<?php

declare(strict_types=1);

namespace Modules\Analytics\Presentation\Admin;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\Permissions;
use Modules\Analytics\Config\Services;

/**
 * Admin funnel report page (Phase-6 deliverable "Analytics funnel dan
 * report"; PRD §17 Phase 6 / §6.12 ANA).
 *
 * GET /admin/analytics/funnel[?days=N] (session filter at the route:
 * guests are redirected to login). Logged-in users without
 * ANALYTICS_READ (e.g. buyers) receive the 403 denied state. The days
 * parameter is validated into [MIN_WINDOW_DAYS, MAX_WINDOW_DAYS]
 * (PRD-silent documented policy; default DEFAULT_WINDOW_DAYS).
 *
 * ViewModel arrays only: the view renders the step table (totals,
 * share-of-entry, step-to-step ratios), the overall conversion, the
 * specimen-interaction engagement ratio and the per-step daily series;
 * no queries or writes in the view.
 *
 * @covers ANA-004
 */
final class FunnelReportController extends Controller
{
    /** Report window defaults and bounds. TBD (PRD silent). */
    public const DEFAULT_WINDOW_DAYS = 30;
    public const MIN_WINDOW_DAYS     = 7;
    public const MAX_WINDOW_DAYS     = 90;

    public function index(): ResponseInterface|string
    {
        if (! service('authorizer')->can(Permissions::ANALYTICS_READ)) {
            return $this->response->setStatusCode(403)->setBody('Permission denied');
        }

        $days = $this->request->getGet('days');

        $window = self::DEFAULT_WINDOW_DAYS;

        if (is_string($days) && ctype_digit($days) && (int) $days > 0) {
            $window = min(self::MAX_WINDOW_DAYS, max(self::MIN_WINDOW_DAYS, (int) $days));
        }

        $since = service('clock')->now()->modify(sprintf('-%d days', $window));

        $query  = Services::analyticsFunnelQuery();
        $report = $query->funnelReport($since);

        return view('admin/analytics/funnel', [
            'since'      => $since->format('Y-m-d'),
            'window'     => $window,
            'steps'      => $report['steps'],
            'overall'    => $report['overall'],
            'engagement' => $report['engagement'],
            'engagementCounts' => $report['engagement_counts'],
            'daily'       => $report['daily'],
            'stepNames'   => $query->funnelSteps(),
        ]);
    }
}
