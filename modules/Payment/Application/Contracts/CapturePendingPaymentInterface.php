<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Contracts;

use Modules\Payment\Application\DTO\CaptureOutcome;

/**
 * Cross-module command seam: server-side capture of a pending payment
 * (PAY-005, wave 4).
 *
 * The Checkout module's provider RETURN landing calls this after the
 * buyer comes back from the approve page (Orders-v2 flow: the merchant
 * backend must capture; the redirect alone never completes a payment).
 * The Payment module resolves the order's pending attempt, captures
 * through the gateway seam with a STABLE idempotency key, cross-checks
 * the reported amount/currency against the ATTEMPT row (the trusted
 * persisted snapshot), and settles successes through the shared
 * serialization protocol the webhook and reconciliation lanes use.
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing
 * this signature is not.
 *
 * @covers PAY-005
 */
interface CapturePendingPaymentInterface
{
    /**
     * @throws \Modules\Payment\Domain\Exceptions\GatewayUnavailable the adapter/transport
     *         refused the capture (e.g. HTTP 422 ORDER_NOT_APPROVED — the buyer returned
     *         without approving); the caller catches and still renders the landing safely.
     */
    public function captureForOrder(int $orderId): CaptureOutcome;
}
