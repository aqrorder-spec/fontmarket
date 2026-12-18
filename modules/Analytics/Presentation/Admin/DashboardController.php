<?php

declare(strict_types=1);

namespace Modules\Analytics\Presentation\Admin;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\Permissions;
use Modules\Analytics\Config\Services;

/**
 * Admin analytics dashboard (ANA-004; PRD §6.12).
 *
 * GET /admin/analytics (session filter at the route: guests are
 * redirected to login). Logged-in users without ANALYTICS_READ (e.g.
 * buyers) receive the 403 denied state. ViewModel arrays only: the view
 * renders the counts table, one daily-series table per headline metric
 * and the top-actors table (ids only); no queries or writes in the view.
 *
 * @covers ANA-004
 */
final class DashboardController extends Controller
{
    /** Dashboard window in days. TBD (PRD silent): 30-day rolling window. */
    private const WINDOW_DAYS = 30;

    public function index(): ResponseInterface|string
    {
        if (! service('authorizer')->can(Permissions::ANALYTICS_READ)) {
            return $this->response->setStatusCode(403)->setBody('Permission denied');
        }

        $since = service('clock')->now()->modify(sprintf('-%d days', self::WINDOW_DAYS));

        $query = Services::analyticsDashboardQuery();

        return view('admin/analytics/dashboard', [
            'since'     => $since->format('Y-m-d'),
            'window'    => self::WINDOW_DAYS,
            'counts'    => $query->eventCounts($since),
            'series'    => [
                'payment.succeeded'        => $query->dailySeries('payment.succeeded', $since),
                'catalog.search_performed' => $query->dailySeries('catalog.search_performed', $since),
            ],
            'topActors' => $query->topActors('payment.succeeded'),
        ]);
    }
}
