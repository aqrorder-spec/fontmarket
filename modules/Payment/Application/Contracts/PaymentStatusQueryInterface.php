<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Contracts;

use Modules\Payment\Application\DTO\PaymentStatusView;

/**
 * Cross-module read seam: latest payment status for an order (the buyer's
 * post-redirect landing page and the account order view consume it;
 * PAY-006 reconciliation reads the full attempt history through the
 * Payment module's own internal query services).
 *
 * Payment status and order status are SEPARATE state machines (PRD
 * §6.6): this seam reports the payment side; the order side is Order's
 * OrderQueryInterface.
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers PAY-005
 */
interface PaymentStatusQueryInterface
{
    /** Latest payment view for the order; null when no attempt exists yet. */
    public function statusForOrder(int $orderId): ?PaymentStatusView;
}
