<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\Queries;

use Closure;
use Modules\Checkout\Application\Contracts\CheckoutSessionQueryInterface;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Payment\Application\DTO\PaymentStatusView;

/**
 * Read side over checkout sessions (CHK-001..004; PRD §6.5) — implements
 * the module-internal CheckoutSessionQueryInterface seam.
 *
 * Buyer-scoped by repository (IDOR floor: foreign/unknown refs are both
 * null); payment status resolves LAZILY (only for sessions that hold an
 * order) through the guarded Payment seam closure injected by
 * Config\Services — so the read path keeps working before the Payment
 * module merges for the sessions it can actually answer (parallel-wave
 * safety; a session only carries an order after a payment module handed
 * one back).
 *
 * Read-only: no authorization gate HERE — the presentation layer sits
 * behind the session filter and passes the actor's own user id.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CheckoutSessionQuery implements CheckoutSessionQueryInterface
{
    /**
     * @param Closure(int): ?PaymentStatusView $paymentStatusResolver guarded Payment seam
     *                                                      (Modules\Checkout\Infrastructure\PaymentProvider)
     */
    public function __construct(
        private readonly CheckoutSessionRepositoryInterface $sessions,
        private readonly Closure $paymentStatusResolver,
    ) {
    }

    public function findForBuyer(int $userId, string $sessionRef): ?CheckoutSessionView
    {
        $session = $this->sessions->findByRefAndBuyer($sessionRef, $userId);

        if ($session === null) {
            return null;
        }

        $snapshot = $session->decodedSnapshot();
        $items    = is_array($snapshot['items'] ?? null) ? array_values($snapshot['items']) : [];

        $paymentStatus = null;

        if ($session->orderId !== null) {
            $resolved      = ($this->paymentStatusResolver)($session->orderId);
            $paymentStatus = $resolved instanceof PaymentStatusView ? $resolved->toArray() : null;
        }

        return new CheckoutSessionView(
            sessionRef: $session->sessionRef,
            status: $session->statusValue(),
            currency: $session->currency,
            subtotalMinor: $session->subtotalMinor,
            discountMinor: $session->discountMinor,
            feeMinor: $session->feeMinor,
            taxMinor: $session->taxMinor,
            totalMinor: $session->totalMinor,
            itemCount: (int) ($snapshot['item_count'] ?? count($items)),
            orderId: $session->orderId,
            paymentAttemptRef: $session->paymentAttemptRef,
            couponCode: $session->couponCode,
            expiresAt: $session->expiresAt,
            createdAt: $session->createdAt,
            items: $items,
            paymentStatus: $paymentStatus,
        );
    }
}
