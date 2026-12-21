<?php

declare(strict_types=1);

namespace Tests\Support\Promotion;

use Modules\Promotion\Domain\Contracts\CouponRedemptionRepositoryInterface;
use Modules\Promotion\Domain\Entities\CouponRedemption;

/**
 * In-memory persistence fake for the redemption ledger (unit lane) — the
 * array is PUBLIC so the coupon-repository fake can count over the same
 * rows (mirrors the cross-table counts the SQL repositories do).
 */
final class InMemoryCouponRedemptionRepository implements CouponRedemptionRepositoryInterface
{
    /** @var list<array<string, mixed>> redemption rows (id sequential from 1) */
    public array $rows = [];

    private int $nextId = 1;

    public function existsForOrder(int $orderId): bool
    {
        foreach ($this->rows as $row) {
            if ((int) ($row['order_id'] ?? 0) === $orderId) {
                return true;
            }
        }

        return false;
    }

    public function insert(CouponRedemption $redemption): CouponRedemption
    {
        $row    = [
            'id'              => $this->nextId++,
            'coupon_id'       => $redemption->couponId,
            'order_id'        => $redemption->orderId,
            'buyer_id'       => $redemption->buyerId,
            'code_snapshot'  => $redemption->codeSnapshot,
            'discount_minor' => $redemption->discountMinor,
            'coupon_snapshot' => $redemption->couponSnapshot,
            'created_at'     => '2026-12-21 12:00:00',
        ];

        $this->rows[] = $row;

        return CouponRedemption::fromRow($row);
    }

    public function listForCoupon(int $couponId, int $page, int $perPage): array
    {
        $rows = array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => (int) ($row['coupon_id'] ?? 0) === $couponId,
        ));

        usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

        $redemptions = [];

        foreach (array_slice($rows, ($page - 1) * $perPage, $perPage) as $row) {
            $redemptions[] = CouponRedemption::fromRow($row);
        }

        return $redemptions;
    }

    public function countForCoupon(int $couponId): int
    {
        $count = 0;

        foreach ($this->rows as $row) {
            if ((int) ($row['coupon_id'] ?? 0) === $couponId) {
                $count++;
            }
        }

        return $count;
    }

    public function countsByCouponIds(array $couponIds): array
    {
        $counts = array_fill_keys(array_map('intval', $couponIds), 0);

        foreach ($this->rows as $row) {
            $couponId = (int) ($row['coupon_id'] ?? 0);

            if (array_key_exists($couponId, $counts)) {
                $counts[$couponId]++;
            }
        }

        return $counts;
    }
}
