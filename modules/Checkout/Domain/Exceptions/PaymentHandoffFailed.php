<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Exceptions;

use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use RuntimeException;

/**
 * The order was placed, but the payment provider could not open the
 * payment session (post-placement handoff failure — session-17 P1):
 * the Payment module surfaces gateway outages, transport timeouts, and
 * invalid provider responses as GatewayUnavailable, and the checkout
 * confirm path translates that into THIS buyer-safe refusal.
 *
 * Semantics carried by the message (all true at throw time):
 *   - the order EXISTS in pending_payment (placement succeeded —
 *     immutable currency/amount; the buyer was never charged);
 *   - NO payment attempt row was created (no session was opened);
 *   - the checkout session stays 'initiated', so a retried confirm
 *     replays the SAME order (idempotency key) and re-initiates
 *     payment — recovery is a retry, not a second order.
 *
 * The ORIGINAL provider failure text (GatewayUnavailable message,
 * including transport internals) rides in ->reason() for the
 * operator-side log ONLY — it is never rendered to the buyer.
 *
 * @covers CHK-004 PAY-002
 */
final class PaymentHandoffFailed extends RuntimeException
{
    public function __construct(private readonly string $reason = '')
    {
        parent::__construct(
            'Your order was placed, but the payment provider could not be reached to start payment. '
            . 'You have not been charged. Please try again in a moment to complete payment.',
        );
    }

    /** Buyer-safe message; the provider failure detail stays internal. */
    public static function fromGatewayFailure(GatewayUnavailable $failure): self
    {
        return new self($failure->getMessage());
    }

    /** Original provider failure text (operator/log lane only). */
    public function reason(): string
    {
        return $this->reason;
    }
}
