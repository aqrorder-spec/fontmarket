<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Commands;

use Modules\Promotion\Application\Contracts\CouponRedemptionRecorderInterface;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Contracts\CouponRedemptionRepositoryInterface;
use Modules\Promotion\Domain\Contracts\CouponRepositoryInterface;
use Modules\Promotion\Domain\Entities\CouponRedemption;
use Modules\Promotion\Domain\Exceptions\CouponExhausted;
use Common\Time\Clock;

/**
 * Redemption recording use case (PRD §6.10; implements the frozen
 * CouponRedemptionRecorderInterface seam consumed by Checkout's confirm
 * transaction).
 *
 * Idempotent on order_id (UNIQUE constraint + the pre-check): a replayed
 * confirm after a partial failure never double-counts a usage slot. The
 * caller owns the transaction (no inner transBegin — the checkout
 * confirm boundary wraps session status + outbox + this row as ONE
 * atomic move, invariant 15).
 *
 * MKT-001 (wave 3): the recorder is ALSO the claim — inside the caller's
 * open transaction it takes the coupon row lock (lockForUpdate) and
 * re-verifies the usage limits through LOCKING counts
 * (countGlobal/UserRedemptionsForUpdate — SELECT ... FOR UPDATE on
 * MySQLi, so the count reads the LATEST committed ledger, not the
 * REPEATABLE READ snapshot), refusing with CouponExhausted when a
 * concurrent confirm's redemption already took the last slot. The
 * confirm-time evaluation upstream stays a pure READ (the UX verdict);
 * this claim is the authoritative, race-free gate.
 *
 * @covers MKT-001 MKT-002 MKT-004
 */
final class RecordCouponRedemption implements CouponRedemptionRecorderInterface
{
    public function __construct(
        private readonly CouponRedemptionRepositoryInterface $redemptions,
        private readonly CouponRepositoryInterface $coupons,
        private readonly Clock $clock,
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

        // MKT-001 (wave 3): the claim — lock the coupon row and re-verify
        // the limits against the LOCKING counts. On MySQL/InnoDB a
        // concurrent confirm on the same coupon blocks on the row lock
        // until this boundary commits, then sees this claim's committed
        // row through its own locking count (the SQLite lane serializes
        // writers at the storage level).
        $coupon = $this->coupons->lockForUpdate($evaluation->couponId);

        if ($coupon === null) {
            // The coupon vanished between evaluation and claim (deleted
            // mid-flight): the claim refuses loudly.
            throw CouponExhausted::globalExhausted();
        }

        // PM5-REM-02 (PM-AUD-05 PM5-PRO-03d): the claim re-validates the
        // LOCKED row — null + the two limits were never the whole gate.
        // The coupon may have been deactivated, or its window closed,
        // between the buyer's confirm-time evaluation and this claim.
        if (! $coupon->isActive) {
            throw CouponExhausted::inactive();
        }

        if (! $coupon->withinWindow($this->clock->nowString())) {
            throw CouponExhausted::outOfWindow();
        }

        if ($coupon->usageLimitGlobal !== null
            && $this->coupons->countGlobalRedemptionsForUpdate((int) $coupon->id) >= $coupon->usageLimitGlobal
        ) {
            throw CouponExhausted::globalExhausted();
        }

        if ($coupon->usageLimitPerUser !== null
            && $this->coupons->countUserRedemptionsForUpdate((int) $coupon->id, $buyerId) >= $coupon->usageLimitPerUser
        ) {
            throw CouponExhausted::userExhausted();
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
