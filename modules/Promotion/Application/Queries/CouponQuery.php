<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Queries;

use Modules\Promotion\Application\Contracts\CouponQueryInterface;
use Modules\Promotion\Application\DTO\CouponView;
use Modules\Promotion\Domain\Contracts\CouponRedemptionRepositoryInterface;
use Modules\Promotion\Domain\Contracts\CouponRepositoryInterface;
use Modules\Promotion\Domain\Entities\Coupon;
use Modules\Promotion\Domain\Entities\CouponRedemption;

/**
 * Admin coupon read model (MKT admin surface) — orchestration only, no
 * raw database tokens (the ERN-5 architecture gate scans Application/Queries).
 *
 * List reads are batched: one coupons page + ONE grouped redemption
 * counts statement (the repo batch-read doctrine, ERN-1 pattern).
 *
 * @covers MKT-001 MKT-002
 */
final class CouponQuery implements CouponQueryInterface
{
    public function __construct(
        private readonly CouponRepositoryInterface $coupons,
        private readonly CouponRedemptionRepositoryInterface $redemptions,
    ) {
    }

    public function list(int $page, int $perPage): array
    {
        $page    = max(1, $page);
        $perPage = max(1, $perPage);

        $rows = $this->coupons->list($page, $perPage);

        if ($rows === []) {
            return [];
        }

        $ids = array_values(array_map(
            static fn (Coupon $coupon): int => (int) $coupon->id,
            $rows,
        ));

        $counts = $this->redemptions->countsByCouponIds($ids);

        $views = [];

        foreach ($rows as $coupon) {
            $views[] = CouponView::fromRow($this->entityRow($coupon), $counts[(int) $coupon->id] ?? 0);
        }

        return $views;
    }

    public function find(int $couponId): ?CouponView
    {
        $coupon = $this->coupons->find($couponId);

        if ($coupon === null) {
            return null;
        }

        return CouponView::fromRow(
            $this->entityRow($coupon),
            $this->redemptions->countForCoupon($couponId),
        );
    }

    public function redemptionsFor(int $couponId, int $page, int $perPage): array
    {
        $rows = $this->redemptions->listForCoupon($couponId, max(1, $page), max(1, $perPage));

        $out = [];

        foreach ($rows as $redemption) {
            $out[] = $this->ledgerRow($redemption);
        }

        return $out;
    }

    public function redemptionCount(int $couponId): int
    {
        return $this->redemptions->countForCoupon($couponId);
    }

    /**
     * Entity -> CouponView::fromRow shape (the view DTO speaks row keys).
     *
     * @return array<string, mixed>
     */
    private function entityRow(Coupon $coupon): array
    {
        return [
            'id'                   => $coupon->id,
            'code'                 => $coupon->code,
            'discount_type'        => $coupon->discountType->value,
            'discount_value'       => $coupon->discountValue,
            'usage_limit_global'   => $coupon->usageLimitGlobal,
            'usage_limit_per_user' => $coupon->usageLimitPerUser,
            'min_cart_amount_minor' => $coupon->minCartAmountMinor,
            'eligible_template_ids' => $coupon->eligibleTemplateIds,
            'starts_at'            => $coupon->startsAt,
            'ends_at'              => $coupon->endsAt,
            'is_active'            => $coupon->isActive,
            'created_at'           => $coupon->createdAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ledgerRow(CouponRedemption $redemption): array
    {
        return [
            'id'              => (int) $redemption->id,
            'order_id'        => (int) $redemption->orderId,
            'buyer_id'        => (int) $redemption->buyerId,
            'code_snapshot'   => $redemption->codeSnapshot,
            'discount_minor'  => (int) $redemption->discountMinor,
            'coupon_snapshot' => $redemption->couponSnapshot,
            'created_at'      => $redemption->createdAt,
        ];
    }
}
