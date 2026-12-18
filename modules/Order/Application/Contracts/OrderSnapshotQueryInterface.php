<?php

declare(strict_types=1);

namespace Modules\Order\Application\Contracts;

use Modules\Order\Application\DTO\OrderWithItems;

/**
 * Cross-module read contract: the committed order snapshot with its items
 * (REA-MAP §3 "OrderSnapshot for Finance"). Consumers:
 *   - License part 3: entitlement issuance after order.paid (LIC-003);
 *   - Finance: ledger entry construction (FIN-001/FIN-003);
 *   - Payment: reconciliation compares provider reports against this
 *     snapshot (PAY-006).
 *
 * Read-only: consumers never mutate order state through this seam
 * (mutations go through OrderStatusMutationInterface).
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers PAY-001 PAY-006 LIC-003 FIN-001
 */
interface OrderSnapshotQueryInterface
{
    /** Full snapshot by internal id; null when the order does not exist. */
    public function orderWithItems(int $orderId): ?OrderWithItems;

    /** Full snapshot by public order number; null when it does not exist. */
    public function orderWithItemsByNumber(string $orderNumber): ?OrderWithItems;
}
