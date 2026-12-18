<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Contracts;

use Modules\Payment\Application\DTO\InitiatePaymentRequest;
use Modules\Payment\Application\DTO\PaymentInstruction;

/**
 * Cross-module command seam: payment initiation (PAY-001/PAY-002).
 *
 * The Checkout module calls this AFTER placing the order (the order
 * snapshot must exist before the buyer is redirected to the gateway).
 * The Payment module cross-checks the amount/currency against the order
 * snapshot through its own OrderSnapshotQueryInterface dependency
 * (PAY-001: amounts verified against the order, never the client) and
 * creates a payment attempt bound to the order.
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers PAY-001 PAY-002
 */
interface InitiatePaymentInterface
{
    /**
     * @throws \Modules\Payment\Domain\Exceptions\AmountMismatch      verified amount != order snapshot
     * @throws \Modules\Payment\Domain\Exceptions\OrderNotPayable     order not in a payable state
     * @throws \Modules\Payment\Domain\Exceptions\GatewayUnavailable   selected provider adapter failed
     */
    public function initiate(InitiatePaymentRequest $request): PaymentInstruction;
}
