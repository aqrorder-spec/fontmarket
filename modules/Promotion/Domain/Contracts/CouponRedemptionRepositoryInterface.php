<?php

declare(strict_types=1);

namespace Modules\Promotion\Domain\Contracts;

use Modules\Promotion\Domain\Entities\CouponRedemption;

/**
 * Coupon redemption persistence contract (PRD §6.10; `coupon_redemptions`).
 *
 * The UNIQUE(order_id) constraint is the idempotence anchor: one coupon
 * per placed order, one redemption row per order — the Checkout module's
 * confirm transaction records through the frozen recorder seam.
 *
 * @covers MKT-002 MKT-004
 */
interface CouponRedemptionRepositoryInterface
{
    /** Idempotence check: the order already carries a redemption row? */
    public function existsForOrder(int $orderId): bool;

    public function insert(CouponRedemption $redemption): CouponRedemption;

    /**
     * Admin ledger read: redemptions of one coupon, newest first,
     * bounded page.
     *
     * @return list<CouponRedemption>
     */
    public function listForCoupon(int $couponId, int $page, int $perPage): array;

    /** Total rows for the ledger pager. */
    public function countForCoupon(int $couponId): int;

    /**
     * Batched per-coupon redemption counts for the admin list page —
     * ONE grouped statement for the whole id set (never a per-row read;
     * the repo batch-read doctrine).
     *
     * @param list<int> $couponIds
     *
     * @return array<int, int> coupon id => redemption count (absent id => 0)
     */
    public function countsByCouponIds(array $couponIds): array;
}
