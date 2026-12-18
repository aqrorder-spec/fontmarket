<?php

declare(strict_types=1);

namespace Modules\Order\Application\Contracts;

use Modules\Order\Application\DTO\OrderCreationResult;
use Modules\Order\Application\DTO\PlaceOrderRequest;

/**
 * Cross-module command seam: order placement (PAY-001, CHK-003/CHK-004).
 *
 * The Checkout module computes the full server-side snapshot (prices,
 * license terms, creator identity, asset versions) and submits it through
 * this seam; the Order module validates the arithmetic, persists the
 * immutable snapshot, appends the order.created outbox event, and returns
 * the created aggregate reference.
 *
 * Idempotency: `PlaceOrderRequest::$idempotencyKey` is UNIQUE in the
 * orders table; re-submitting the same key returns the ORIGINAL creation
 * result (no duplicate orders — CHK-004 double-submit safety; invariant 6
 * spirit applied at the aggregate boundary).
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
interface PlaceOrderInterface
{
    public function place(PlaceOrderRequest $request): OrderCreationResult;
}
