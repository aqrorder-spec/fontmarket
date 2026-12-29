<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure;

use Modules\Notification\Application\Contracts\OrderRecipientQueryInterface;

/**
 * The buyer behind an order, read through the Order module's frozen snapshot
 * seam (PM5-REM-01, PM5-NOT-03). Mirrors UserQueryProvider: Notification owns
 * the port, the sibling module answers it.
 */
final class OrderRecipientProvider implements OrderRecipientQueryInterface
{
    public function buyerIdForOrder(int $orderId): ?int
    {
        $order = \Modules\Order\Config\Services::orderSnapshotQuery()->orderWithItems($orderId)?->order;
        $buyer = $order['buyer_id'] ?? null;

        return $buyer === null ? null : (int) $buyer;
    }
}
