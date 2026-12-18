<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure;

use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;

/**
 * Order seam resolver for the Payment module (PAY-001/PAY-007): one
 * guarded bridge to the frozen cross-module contracts
 * (Modules\Order\Application\Contracts\{OrderSnapshotQueryInterface,
 * OrderStatusMutationInterface}) that the Order module registers as the
 * services `orderSnapshotQuery` + `orderStatusMutation` under
 * Modules\Order\Config\Services (the License module resolves the same
 * seam through its OrderSnapshotProvider — the class_exists guard is
 * needed because the Order module merges in the SAME wave and may be
 * absent at bootstrap time).
 *
 * PHP-level coupling is exactly this file: everything else in Payment
 * consumes the interfaces only. The FK dependencies in migration 0800
 * are DATABASE-level (fixed PLAN §3 order), independent of this
 * resolver.
 *
 * @covers PAY-001 PAY-003 PAY-007
 */
final class OrderSeamProvider
{
    /** Order module services registrar (wave-4 sibling module). */
    private const ORDER_SERVICES = 'Modules\\Order\\Config\\Services';

    public static function orderSnapshotQuery(): OrderSnapshotQueryInterface
    {
        self::assertOrderServicesRegistered();

        /** @var OrderSnapshotQueryInterface $query */
        $query = \Modules\Order\Config\Services::orderSnapshotQuery();

        return $query;
    }

    public static function orderStatusMutation(): OrderStatusMutationInterface
    {
        self::assertOrderServicesRegistered();

        /** @var OrderStatusMutationInterface $mutation */
        $mutation = \Modules\Order\Config\Services::orderStatusMutation();

        return $mutation;
    }

    /**
     * True when the Order module's services registrar is installed.
     */
    public static function orderModuleInstalled(): bool
    {
        return class_exists(self::ORDER_SERVICES)
            && method_exists(self::ORDER_SERVICES, 'orderSnapshotQuery')
            && method_exists(self::ORDER_SERVICES, 'orderStatusMutation');
    }

    /**
     * Fail loud on resolution (pre-system wiring mistakes), never
     * silently: the webhook surface returns 401/500 envelopes, and the
     * missing-Order case is a deployment mistake worth surfacing.
     */
    private static function assertOrderServicesRegistered(): void
    {
        if (! self::orderModuleInstalled()) {
            throw new \RuntimeException(
                'The Order module services (orderSnapshotQuery/orderStatusMutation) are not registered; '
                . 'Payment requires the Order module (wave-4 sibling). '
                . 'Install/merge modules/Order.',
            );
        }
    }
}
