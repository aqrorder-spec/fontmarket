<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure;

use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;

/**
 * Order seam resolver for Finance (FIN-001/FIN-002): one guarded bridge to
 * the frozen cross-module contract
 * (Modules\Order\Application\Contracts\OrderSnapshotQueryInterface) that
 * the Order module registers as the service `orderSnapshotQuery` under
 * Modules\Order\Config\Services (License resolves the same seam this way —
 * see Modules\License\Infrastructure\OrderSnapshotProvider; the
 * class_exists guard is here because the Order module merged in the same
 * wave family and bootstrap order must not hard-fail).
 *
 * PHP-level coupling is exactly this file: everything else in Finance
 * consumes the interface only. The FK dependency in migration 1100 is a
 * DATABASE-level dependency (fixed PLAN §3 order), independent of this
 * resolver.
 *
 * @covers FIN-001 FIN-002
 */
final class OrderSnapshotProvider
{
    /** Order module services registrar (wave-7 sibling module). */
    private const ORDER_SERVICES = 'Modules\\Order\\Config\\Services';

    public static function orderSnapshotQuery(): OrderSnapshotQueryInterface
    {
        self::assertOrderServicesRegistered();

        /** @var OrderSnapshotQueryInterface $query */
        $query = \Modules\Order\Config\Services::orderSnapshotQuery();

        return $query;
    }

    /**
     * True when the Order module's services registrar is installed. The
     * 'order.paid' subscriber PROPAGATES failures to the outbox drain's
     * bounded retry (FIN-CP02/F02), so a missing Order module surfaces as
     * a retried-then-failed outbox row (last_error), while the manual
     * replay surfaces the reason directly.
     */
    public static function orderModuleInstalled(): bool
    {
        return class_exists(self::ORDER_SERVICES)
            && method_exists(self::ORDER_SERVICES, 'orderSnapshotQuery');
    }

    /**
     * Fail loud on resolution (pre-system wiring mistakes), never silently.
     */
    private static function assertOrderServicesRegistered(): void
    {
        if (! self::orderModuleInstalled()) {
            throw new \RuntimeException(
                'The Order module services (orderSnapshotQuery) are not registered; '
                . 'Finance settlement requires the Order module (wave-7 sibling). '
                . 'Install/merge modules/Order — settlements replay via the order.paid '
                . 'subscription or manual reconciliation once present.',
            );
        }
    }
}
