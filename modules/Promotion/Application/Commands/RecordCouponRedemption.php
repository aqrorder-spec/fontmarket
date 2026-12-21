<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Commands;

use Modules\Promotion\Application\Contracts\CouponRedemptionRecorderInterface;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Contracts\CouponRedemptionRepositoryInterface;
use Modules\Promotion\Domain\Entities\CouponRedemption;

/**
 * Redemption recording use case (PRD §6.10; implements the frozen
 * CouponRedemptionRecorderInterface seam consumed by Checkout's confirm
 * transaction).
 *
 * Idempotent on order_id (UNIQUE constraint + the pre-check): a replayed
 * confirm after a partial failure never double-counts a usage slot. The
 * caller owns the transaction (no inner transBegin — the checkout
 * confirm transaction wraps session status + outbox + this row as ONE
 * atomic move, invariant 15).
 *
 * @covers MKT-002 MKT-004
 */
final class RecordCouponRedemption implements CouponRedemptionRecorderInterface
{
    public function __construct(
        private readonly CouponRedemptionRepositoryInterface $redemptions,
    ) {
    }

    public function record(CouponEvaluation $evaluation, int $orderId, int $buyerId): void
    {
        if ($this->redemptions->existsForOrder($orderId)) {
            // Idempotent replay: the placed order already carries its
            // redemption row — a second row would violate UNIQUE(order_id)
            // and double-count the usage slot.
            return;
        }

        $this->redemptions->insert(CouponRedemption::record(
            couponId: $evaluation->couponId,
            orderId: $orderId,
            buyerId: $buyerId,
            codeSnapshot: $evaluation->code,
            discountMinor: $evaluation->discountMinor,
            couponSnapshotJson: json_encode($evaluation->snapshot, JSON_THROW_ON_ERROR),
        ));
    }
}
