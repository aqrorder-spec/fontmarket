<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\Contracts;

use Modules\Checkout\Application\DTO\CheckoutSessionView;

/**
 * Buyer-scoped checkout session read contract (CHK-001..004; PRD §6.5):
 * the read surface behind the session landing/return page. The buyer's
 * view of one session — row facts, decoded initiation snapshot, and the
 * payment-side status (PAY-005) once an order exists.
 *
 * Module-internal application seam (the landing page controller lives in
 * this module); cross-module consumers read orders/payments through their
 * own seams, not through checkout sessions.
 *
 * Adding methods later is backward-compatible; changing this signature
 * is not — treat as frozen surface.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
interface CheckoutSessionQueryInterface
{
    /**
     * The buyer's session view; null for unknown OR foreign session refs
     * (indistinguishable by design — IDOR discipline; callers render
     * 404-ish behavior, never exceptions, on the read path).
     */
    public function findForBuyer(int $userId, string $sessionRef): ?CheckoutSessionView;
}
