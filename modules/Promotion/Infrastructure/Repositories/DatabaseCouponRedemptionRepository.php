<?php

declare(strict_types=1);

namespace Modules\Promotion\Infrastructure\Repositories;

use Modules\Promotion\Domain\Contracts\CouponRedemptionRepositoryInterface;
use Modules\Promotion\Domain\Entities\CouponRedemption;
use Modules\Promotion\Infrastructure\Models\CouponRedemptionModel;

/**
 * CI4 implementation of the coupon redemption repository (PRD §6.10;
 * MKT-002/004) — insert-only ledger with batched count/grouped reads.
 *
 * @covers MKT-002 MKT-004
 */
final class DatabaseCouponRedemptionRepository implements CouponRedemptionRepositoryInterface
{
    /** Entity-hydration projection (full ledger row). */
    private const PROJECTION = 'id, coupon_id, order_id, buyer_id, code_snapshot, '
        . 'discount_minor, coupon_snapshot, created_at';

    public function __construct(
        private readonly CouponRedemptionModel $model,
    ) {
    }

    public function existsForOrder(int $orderId): bool
    {
        return $this->model->builder()
            ->select('id')
            ->where('order_id', $orderId)
            ->limit(1)
            ->get()
            ->getRowArray() !== null;
    }

    public function insert(CouponRedemption $redemption): CouponRedemption
    {
        $this->model->insert([
            'coupon_id'      => $redemption->couponId,
            'order_id'       => $redemption->orderId,
            'buyer_id'       => $redemption->buyerId,
            'code_snapshot'  => $redemption->codeSnapshot,
            'discount_minor' => $redemption->discountMinor,
            'coupon_snapshot' => $redemption->couponSnapshot,
        ]);

        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', (int) $this->model->getInsertID())
            ->limit(1)
            ->get()
            ->getRowArray();

        if ($row === null) {
            throw new \RuntimeException('Coupon redemption was not readable after insert.');
        }

        return CouponRedemption::fromRow($row);
    }

    public function listForCoupon(int $couponId, int $page, int $perPage): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('coupon_id', $couponId)
            ->orderBy('id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        $redemptions = [];

        foreach ($rows as $row) {
            $redemptions[] = CouponRedemption::fromRow($row);
        }

        return $redemptions;
    }

    public function countForCoupon(int $couponId): int
    {
        return (int) $this->model->builder()
            ->select('COUNT(*) AS n')
            ->where('coupon_id', $couponId)
            ->get()
            ->getRowArray()['n'] ?? 0;
    }

    public function countsByCouponIds(array $couponIds): array
    {
        if ($couponIds === []) {
            return [];
        }

        $rows = $this->model->builder()
            ->select('coupon_id, COUNT(*) AS n')
            ->whereIn('coupon_id', array_map('intval', $couponIds))
            ->groupBy('coupon_id')
            ->get()
            ->getResultArray();

        // Zero-fill the requested set (contract: absent id => 0).
        $counts = array_fill_keys(array_map('intval', $couponIds), 0);

        foreach ($rows as $row) {
            $counts[(int) $row['coupon_id']] = (int) $row['n'];
        }

        return $counts;
    }
}
