<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Contracts;

use Modules\Promotion\Application\DTO\CouponEvaluation;

/**
 * Frozen cross-module seam: record the coupon redemption fact for a
 * placed order (PRD §6.10 "disimpan dalam snapshot order" — the order
 * row carries the coupon snapshot; this ledger row carries the usage
 * count + the same snapshot keyed by order id).
 *
 * Called by the Checkout module's confirm use case INSIDE its final
 * transaction; idempotent on order_id (UNIQUE) so a replayed confirm
 * after a partial failure never double-counts.
 *
 * Implementation: Modules\Promotion\Application\Commands\
 * RecordCouponRedemption.
 *
 * @covers MKT-002 MKT-004
 */
interface CouponRedemptionRecorderInterface
{
    /**
     * Record the redemption unless the order already carries one (same
     * transaction as the caller — no inner transBegin).
     *
     * @param CouponEvaluation $evaluation the confirm-time LIVE evaluation result
     * @param int              $orderId    the placed order id
     * @param int              $buyerId    the buyer
     */
    public function record(CouponEvaluation $evaluation, int $orderId, int $buyerId): void;
}
