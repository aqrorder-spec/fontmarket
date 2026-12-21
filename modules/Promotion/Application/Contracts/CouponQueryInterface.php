<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Contracts;

use Modules\Promotion\Application\DTO\CouponView;

/**
 * Admin coupon read model (MKT admin surface: list with live usage
 * counters, edit detail, redemption ledger).
 *
 * Implementation: Modules\Promotion\Application\Queries\CouponQuery.
 *
 * @covers MKT-001 MKT-002
 */
interface CouponQueryInterface
{
    /**
     * List page with live redemption counters — ONE coupons page read +
     * ONE grouped counts statement (batch doctrine), newest first.
     *
     * @return list<CouponView>
     */
    public function list(int $page, int $perPage): array;

    public function find(int $couponId): ?CouponView;

    /**
     * Redemption ledger for one coupon (admin), newest first.
     *
     * @return list<array<string, mixed>> rows: order id, buyer id, code
     *                                      snapshot, discount_minor,
     *                                      coupon_snapshot, created_at
     */
    public function redemptionsFor(int $couponId, int $page, int $perPage): array;

    /** Ledger row count for the pager. */
    public function redemptionCount(int $couponId): int;
}
