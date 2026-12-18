<?php

declare(strict_types=1);

namespace Modules\Checkout\Infrastructure;

use Modules\Order\Application\Contracts\PlaceOrderInterface;

/**
 * Order seam resolver for Checkout (CHK-003/CHK-004): one guarded bridge
 * to the frozen cross-module contract
 * Modules\Order\Application\Contracts\PlaceOrderInterface that the Order
 * module registers as the service `placeOrder` under
 * Modules\Order\Config\Services (the License module's part-3
 * OrderSnapshotProvider is the pattern source — mirrored here for the
 * placement seam).
 *
 * The class_exists + method_exists guard exists because wave modules may
 * be absent at bootstrap time in parallel-branch sandboxes; in the merged
 * tree the Order module ships with the mainline and the guard is a no-op.
 * PHP-level coupling is exactly this file: everything else in Checkout
 * consumes the interface only.
 *
 * @covers CHK-003 CHK-004
 */
final class OrderPlacementProvider
{
    /** Order module services registrar (merged mainline module). */
    private const ORDER_SERVICES = 'Modules\\Order\\Config\\Services';

    public static function placeOrder(): PlaceOrderInterface
    {
        self::assertOrderServicesRegistered();

        /** @var PlaceOrderInterface $placement */
        $placement = \Modules\Order\Config\Services::placeOrder();

        return $placement;
    }

    /**
     * True when the Order module's placement registrar is installed. Used
     * by diagnostics/logging to distinguish "dependency not merged yet"
     * from a live placement error.
     */
    public static function orderModuleInstalled(): bool
    {
        return class_exists(self::ORDER_SERVICES)
            && method_exists(self::ORDER_SERVICES, 'placeOrder');
    }

    /**
     * Fail loud on resolution (pre-system wiring mistakes), never silently:
     * confirm-time placement without the Order module must be a visible
     * outage, not a silent no-op order.
     */
    private static function assertOrderServicesRegistered(): void
    {
        if (! self::orderModuleInstalled()) {
            throw new \RuntimeException(
                'The Order module services (placeOrder) are not registered; '
                . 'Checkout confirmation requires the Order module placement seam. '
                . 'Install/merge modules/Order before confirming checkout sessions.',
            );
        }
    }
}
