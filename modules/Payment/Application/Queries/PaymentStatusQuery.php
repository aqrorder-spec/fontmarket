<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Queries;

use Modules\Payment\Application\Contracts\PaymentStatusQueryInterface;
use Modules\Payment\Application\DTO\PaymentStatusView;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;

/**
 * Latest payment-side status for one order (PAY-005/PAY-006 read side) —
 * implements the frozen cross-module seam PaymentStatusQueryInterface
 * verbatim.
 *
 * Consumers: the buyer's post-redirect landing page and the account
 * order view (via Checkout/Order surfaces that resolve
 * service('paymentStatusQuery')). Payment status and order status are
 * SEPARATE machines (PRD §6.6): this query reports the payment side
 * only — the latest attempt plus the status of the transaction recorded
 * for it (null while no provider confirmation has landed).
 *
 * @covers PAY-005
 */
final class PaymentStatusQuery implements PaymentStatusQueryInterface
{
    public function __construct(
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly PaymentTransactionRepositoryInterface $transactions,
    ) {
    }

    /** Latest payment view for the order; null when no attempt exists yet. */
    public function statusForOrder(int $orderId): ?PaymentStatusView
    {
        $attempt = $this->attempts->latestForOrder($orderId);

        if ($attempt === null) {
            return null;
        }

        $transaction = $this->transactions->findForAttempt((int) $attempt->id);

        return new PaymentStatusView(
            orderId: $orderId,
            provider: $attempt->provider,
            attemptReference: $attempt->attemptRef,
            attemptStatus: $attempt->statusValue(),
            transactionStatus: $transaction?->statusValue(),
            amountMinor: $attempt->amountMinor,
            currency: $attempt->currency,
            updatedAt: $attempt->updatedAt ?? $attempt->createdAt,
        );
    }
}
