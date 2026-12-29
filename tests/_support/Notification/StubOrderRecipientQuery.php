<?php

declare(strict_types=1);

namespace Tests\Support\Notification;

use Modules\Notification\Application\Contracts\OrderRecipientQueryInterface;

/**
 * Order → buyer fixture for the recipient lanes (PM5-REM-01).
 */
final class StubOrderRecipientQuery implements OrderRecipientQueryInterface
{
    /** @param array<int, int> $buyers order id => buyer id */
    public function __construct(private readonly array $buyers = [])
    {
    }

    public function buyerIdForOrder(int $orderId): ?int
    {
        return $this->buyers[$orderId] ?? null;
    }
}
