<?php

declare(strict_types=1);

namespace Tests\Support\Promotion;

use Modules\Promotion\Domain\Contracts\CouponRepositoryInterface;
use Modules\Promotion\Domain\Entities\Coupon;

/**
 * In-memory persistence fake for the Promotion module unit lane: full
 * coupon repository surface over one array (the EvaluateCoupon use case
 * and the admin commands run without a database; counts are recomputed
 * from the redemption fake rows shared into it).
 */
final class InMemoryCouponRepository implements CouponRepositoryInterface
{
    /** @var list<array<string, mixed>> coupon rows (id sequential from 1) */
    public array $rows = [];

    private int $nextId = 1;

    /**
     * @param InMemoryCouponRedemptionRepository|null $redemptions shared redemption ledger (counts mirror the SQL cross-table counts)
     */
    public function __construct(
        private readonly ?InMemoryCouponRedemptionRepository $redemptions = null,
    ) {
    }

    public function findActiveByCode(string $code): ?Coupon
    {
        foreach ($this->rows as $row) {
            if ($row['code'] === strtoupper(trim($code)) && (bool) $row['is_active']) {
                return Coupon::fromRow($row);
            }
        }

        return null;
    }

    public function findByCode(string $code): ?Coupon
    {
        foreach ($this->rows as $row) {
            if ($row['code'] === strtoupper(trim($code))) {
                return Coupon::fromRow($row);
            }
        }

        return null;
    }

    public function find(int $couponId): ?Coupon
    {
        foreach ($this->rows as $row) {
            if ((int) $row['id'] === $couponId) {
                return Coupon::fromRow($row);
            }
        }

        return null;
    }

    public function list(int $page, int $perPage): array
    {
        $rows = array_values($this->rows);

        usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

        $coupons = [];

        foreach (array_slice($rows, ($page - 1) * $perPage, $perPage) as $row) {
            $coupons[] = Coupon::fromRow($row);
        }

        return $coupons;
    }

    public function insert(Coupon $coupon): Coupon
    {
        $row    = $coupon->toInsertRow();
        $row['id'] = $this->nextId++;

        $this->rows[] = $row;

        return Coupon::fromRow($row);
    }

    public function updateRules(Coupon $coupon): void
    {
        foreach ($this->rows as $index => $row) {
            if ((int) $row['id'] === (int) $coupon->id) {
                $updated         = $coupon->toRulesUpdateRow();
                $updated['id']    = (int) $coupon->id;
                $this->rows[$index] = $updated;

                return;
            }
        }
    }

    public function updateActive(int $couponId, bool $isActive): void
    {
        foreach ($this->rows as $index => $row) {
            if ((int) $row['id'] === $couponId) {
                $this->rows[$index]['is_active'] = $isActive ? 1 : 0;

                return;
            }
        }
    }

    public function countGlobalRedemptions(int $couponId): int
    {
        return $this->redemptions?->countForCoupon($couponId) ?? 0;
    }

    public function countUserRedemptions(int $couponId, int $userId): int
    {
        $count = 0;

        foreach ($this->redemptions?->rows ?? [] as $row) {
            if ((int) ($row['coupon_id'] ?? 0) === $couponId && (int) ($row['buyer_id'] ?? 0) === $userId) {
                $count++;
            }
        }

        return $count;
    }
    // ------------------------------------------------------------------
    // MKT-001 (wave 3) claim seams — the unit lane serializes nothing
    // (storage is the in-memory array; the claim re-check semantics are
    // what the lanes exercise).
    // ------------------------------------------------------------------

    public function lockForUpdate(int $couponId): ?Coupon
    {
        return $this->find($couponId);
    }

    public function countGlobalRedemptionsForUpdate(int $couponId): int
    {
        return $this->countGlobalRedemptions($couponId);
    }

    public function countUserRedemptionsForUpdate(int $couponId, int $userId): int
    {
        return $this->countUserRedemptions($couponId, $userId);
    }


}