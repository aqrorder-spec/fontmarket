<?php

declare(strict_types=1);

namespace Modules\Notification\Application\Contracts;

/**
 * Recipient resolution for ORDER-DERIVED events (PM5-REM-01, PM-AUD-05
 * finding PM5-NOT-03): when a payload carries no recipient key, the buyer of
 * the order it names is the addressee. Read through the Order module's frozen
 * snapshot seam; null when the order does not resolve.
 */
interface OrderRecipientQueryInterface
{
    public function buyerIdForOrder(int $orderId): ?int;
}
