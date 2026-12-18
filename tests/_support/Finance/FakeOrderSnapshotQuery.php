<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\DTO\OrderWithItems;

/**
 * Frozen Order snapshot fake for Finance unit lanes (FIN-001/002): the
 * settlement/adjustment commands consume the OrderSnapshotQuery seam —
 * tests inject snapshots without the Order module's database.
 */
final class FakeOrderSnapshotQuery implements OrderSnapshotQueryInterface
{
    private ?OrderWithItems $snapshot = null;

    public function setSnapshot(?OrderWithItems $snapshot): void
    {
        $this->snapshot = $snapshot;
    }

    public function orderWithItems(int $orderId): ?OrderWithItems
    {
        return $this->snapshot !== null && $this->snapshot->id === $orderId
            ? $this->snapshot
            : null;
    }

    public function orderWithItemsByNumber(string $orderNumber): ?OrderWithItems
    {
        return $this->snapshot !== null && $this->snapshot->orderNumber === $orderNumber
            ? $this->snapshot
            : null;
    }
}
