<?php

declare(strict_types=1);

namespace Modules\Admin\Presentation\Admin;

use CodeIgniter\Controller;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use DateTimeImmutable;
use Modules\Admin\Application\Contracts\AuditLogQueryInterface;
use Modules\Admin\Config\AdminRules;
use Modules\Admin\Application\Contracts\UsersMonitorQueryInterface;
use Modules\Analytics\Application\Contracts\AnalyticsDashboardQueryInterface;
use Modules\Catalog\Application\Contracts\ModerationQueueQueryInterface;
use Modules\Finance\Application\Contracts\FinanceOverviewQueryInterface;
use Modules\Finance\Application\DTO\FinanceTotals;
use Modules\Order\Application\Contracts\OrderQueryInterface;
use Modules\Payment\Application\Contracts\PaymentAdminQueryInterface;

/**
 * Admin umbrella dashboard — GET /admin (PRD §6.14 ADM; REA-MAP §3
 * module 17).
 *
 * GATING MODEL (per-tile capability flags): the page is visible to any
 * authenticated actor holding at least ONE of the dashboard read
 * permissions; every tile is rendered ONLY when its own permission is
 * held (Authorizer::can / capabilityFlags pattern) — an actor without
 * e.g. FINANCE_LEDGER_READ simply sees no finance tile. An actor with
 * none of the five is denied through the umbrella gate
 * (requirePermission(ADMIN_AUDIT_READ) → AuthorizationDeniedException).
 *
 * Tile → permission map:
 *   finance     → FINANCE_LEDGER_READ   (FinanceOverviewQuery::totalsByPeriod)
 *   analytics   → ANALYTICS_READ        (AnalyticsDashboardQuery::eventCounts)
 *   orders      → ORDERS_ANY_READ       (OrderQuery::listAll latest page)
 *   payments    → ORDERS_ANY_READ       (PaymentAdminQuery::listAttempts)
 *   moderation  → ADMIN_AUDIT_READ      (aggregate queue count — no dedicated
 *                                         moderation permission exists in the
 *                                         shared permission set consulted by
 *                                         this wave; treated as umbrella
 *                                         telemetry. NEEDS_REVIEW if a
 *                                         catalog moderation permission lands.)
 *   audit       → ADMIN_AUDIT_READ      (AuditLogQuery::actionSummary)
 *
 * Cross-module collaborators arrive through their owning modules' Config
 * Services factories (explicit wiring); assembleTiles() takes them as
 * parameters so the tile logic is unit-testable with fakes without any
 * service-locator coupling.
 *
 * @covers ADM (dashboard)
 */
final class DashboardController extends Controller
{
    /** The dashboard read permissions consulted for tile capability flags. */
    private const TILE_PERMISSIONS = [
        Permissions::ADMIN_AUDIT_READ,
        Permissions::ADMIN_USERS_MANAGE,
        Permissions::FINANCE_LEDGER_READ,
        Permissions::ANALYTICS_READ,
        Permissions::ORDERS_ANY_READ,
    ];

    public function index(): string
    {
        $authorizer = service('authorizer');
        assert($authorizer instanceof Authorizer);

        $flags = $authorizer->capabilityFlags(self::TILE_PERMISSIONS);

        if (! in_array(true, $flags, true)) {
            // Umbrella gate: no dashboard capability at all → deny with the
            // audit read permission as the canonical admin read gate.
            $authorizer->requirePermission(Permissions::ADMIN_AUDIT_READ);
        }

        $now = service('clock')->now();

        $tiles = self::assembleTiles(
            $authorizer,
            $now,
            \Modules\Finance\Config\Services::financeOverviewQuery(),
            \Modules\Analytics\Config\Services::analyticsDashboardQuery(),
            \Modules\Order\Config\Services::orderQuery(),
            \Modules\Payment\Config\Services::paymentAdminQuery(),
            \Modules\Catalog\Config\Services::moderationQueueQuery(),
            \Modules\Admin\Config\Services::auditLogQuery(),
            \Modules\Admin\Config\Services::usersMonitorQuery(),
        );

        return view('admin/admin/dashboard', [
            'tiles' => $tiles,
            'flags' => $flags,
        ]);
    }

    /**
     * Pure tile assembly (unit-test seam — collaborators in, ViewModel
     * arrays out; no service-locator access, no I/O of its own).
     *
     * @param DateTimeImmutable $now window end (window start = now - AdminRules::DASHBOARD_WINDOW_DAYS)
     *
     * @return array<string, array<string, mixed>> tile key => payload; a tile
     *         key is present ONLY when the actor's permission covers it
     */
    public static function assembleTiles(
        Authorizer $authorizer,
        DateTimeImmutable $now,
        FinanceOverviewQueryInterface $finance,
        AnalyticsDashboardQueryInterface $analytics,
        OrderQueryInterface $orders,
        PaymentAdminQueryInterface $payments,
        ModerationQueueQueryInterface $moderation,
        AuditLogQueryInterface $audit,
        UsersMonitorQueryInterface $users,
    ): array {
        $tiles = [];

        $since = $now->modify(sprintf('-%d days', AdminRules::DASHBOARD_WINDOW_DAYS));
        $small = PageRequest::fromQuery(['page' => 1, 'perPage' => 5], [], 'newest');
        $one   = PageRequest::fromQuery(['page' => 1, 'perPage' => 1], [], 'newest');

        if ($authorizer->can(Permissions::FINANCE_LEDGER_READ)) {
            /** @var list<FinanceTotals> $totals */
            $totals = $finance->totalsByPeriod($since, $now);

            $tiles['finance'] = [
                'window_start' => $since->format('Y-m-d'),
                'totals'       => array_map(
                    static fn (FinanceTotals $row): array => $row->toArray(),
                    $totals,
                ),
            ];
        }

        if ($authorizer->can(Permissions::ANALYTICS_READ)) {
            $tiles['analytics'] = [
                'window_start' => $since->format('Y-m-d'),
                'counts'       => $analytics->eventCounts($since),
            ];
        }

        if ($authorizer->can(Permissions::ORDERS_ANY_READ)) {
            $ordersPage = $orders->listAll([], $small);

            $tiles['orders'] = [
                'total'  => $ordersPage->total,
                'recent' => count($ordersPage->items),
            ];

            $paymentsPage = $payments->listAttempts([], $small);

            $tiles['payments'] = [
                'total'  => $paymentsPage->total,
                'recent' => count($paymentsPage->items),
            ];
        }

        if ($authorizer->can(Permissions::ADMIN_USERS_MANAGE)) {
            // PM-RIDER-01 (PM-AUD-05 §5.7, 2026-12-30): the users monitor
            // tile — a holder of ONLY admin.users.manage previously saw an
            // EMPTY dashboard (the permission was listed in
            // TILE_PERMISSIONS but no tile was ever assembled for it). The
            // read is the existing monitor query (id/email/active/created_at
            // only — no hashes, no tokens, no IPs).
            $usersPage = $users->list($small);

            $tiles['users'] = [
                'total'  => $usersPage->total,
                'recent' => count($usersPage->items),
            ];
        }

        if ($authorizer->can(Permissions::ADMIN_AUDIT_READ)) {
            $queuePage = $moderation->listQueue($one);

            $tiles['moderation'] = [
                'total' => $queuePage->total,
            ];

            $tiles['audit'] = [
                'summary' => $audit->actionSummary(),
            ];
        }

        return $tiles;
    }
}
