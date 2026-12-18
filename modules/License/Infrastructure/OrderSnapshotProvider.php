<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure;

use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;

/**
 * Order seam resolver for License part 3 (LIC-003): one guarded bridge to
 * the frozen cross-module contracts
 * (Modules\Order\Application\Contracts\{OrderSnapshotQueryInterface,
 * OrderStatusMutationInterface}) that the Order module registers as the
 * services `orderSnapshotQuery` + `orderStatusMutation` under
 * Modules\Order\Config\Services (Catalog resolves the License seam the
 * same direct way — see Catalog\Config\Services::licenseOptionQuery(); the
 * class_exists guard is added here because the Order module merges in the
 * SAME wave and may be absent at bootstrap time).
 *
 * PHP-level coupling is exactly this file: everything else in License
 * part 3 consumes the interfaces only. The FK dependency in migration
 * 0900 is a DATABASE-level dependency (fixed PLAN §3 order), independent
 * of this resolver.
 *
 * @covers LIC-003
 */
final class OrderSnapshotProvider
{
    /** Order module services registrar (wave-7 parallel module). */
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
     * True when the Order module's services registrar is installed. Used by
     * the Config\Services 'order.paid' handler's failure path logging to
     * distinguish "dependency not merged yet" from a live issuance error.
     */
    public static function orderModuleInstalled(): bool
    {
        return class_exists(self::ORDER_SERVICES)
            && method_exists(self::ORDER_SERVICES, 'orderSnapshotQuery')
            && method_exists(self::ORDER_SERVICES, 'orderStatusMutation');
    }

    /**
     * Fail loud on resolution (pre-system wiring mistakes), never silently:
     * the 'order.paid' subscription catches Throwable and logs, so a
     * missing Order module degrades to logged no-op issuance, while the
     * manual spark retry surfaces the reason directly.
     */
    private static function assertOrderServicesRegistered(): void
    {
        if (! self::orderModuleInstalled()) {
            throw new \RuntimeException(
                'The Order module services (orderSnapshotQuery/orderStatusMutation) are not registered; '
                . 'License part 3 issuance requires the Order module (wave-7 sibling). '
                . 'Install/merge modules/Order or re-run spark license:issue-entitlements afterwards.',
            );
        }
    }
}
