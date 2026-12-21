<?php

declare(strict_types=1);

namespace Modules\Promotion\Infrastructure\Repositories;

use Modules\Promotion\Domain\Contracts\CouponRepositoryInterface;
use Modules\Promotion\Domain\Entities\Coupon;
use Modules\Promotion\Infrastructure\Models\CouponModel;
use Modules\Promotion\Infrastructure\Models\CouponRedemptionModel;

/**
 * CI4 implementation of the coupon repository (PRD §6.10; MKT-001/002).
 *
 * Reads use explicit column projections with deterministic ordering;
 * usage counts are COUNT queries over `coupon_redemptions` (no per-row
 * fan-out). Writes: insert (admin create) / updateRules (admin edit) /
 * updateActive (lifecycle switch) — the money-shaped rules never mutate
 * through any other path.
 *
 * @covers MKT-001 MKT-002
 */
final class DatabaseCouponRepository implements CouponRepositoryInterface
{
    /** Entity-hydration projection (full coupon row). */
    private const PROJECTION = 'id, code, discount_type, discount_value, usage_limit_global, '
        . 'usage_limit_per_user, min_cart_amount_minor, eligible_license_templates, starts_at, '
        . 'ends_at, is_active, created_at, updated_at';

    public function __construct(
        private readonly CouponModel $model,
        private readonly CouponRedemptionModel $redemptions,
    ) {
    }

    public function findActiveByCode(string $code): ?Coupon
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('code', strtoupper(trim($code)))
            ->where('is_active', 1)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Coupon::fromRow($row);
    }

    public function findByCode(string $code): ?Coupon
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('code', strtoupper(trim($code)))
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Coupon::fromRow($row);
    }

    public function find(int $couponId): ?Coupon
    {
        /** @var Coupon|null $coupon entity via model returnType + reconstruct() seam */
        $coupon = $this->model->find($couponId);

        return $coupon instanceof Coupon ? $coupon : null;
    }

    public function list(int $page, int $perPage): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->orderBy('id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        $coupons = [];

        foreach ($rows as $row) {
            $coupons[] = Coupon::fromRow($row);
        }

        return $coupons;
    }

    public function insert(Coupon $coupon): Coupon
    {
        $this->model->insert($coupon->toInsertRow());

        $couponId = (int) $this->model->getInsertID();

        $stored = $this->find($couponId);

        if ($stored === null) {
            throw new \RuntimeException(sprintf('Coupon #%d was not readable after insert.', $couponId));
        }

        return $stored;
    }

    public function updateRules(Coupon $coupon): void
    {
        $this->model->update((int) $coupon->id, $coupon->toRulesUpdateRow());
    }

    public function updateActive(int $couponId, bool $isActive): void
    {
        $this->model->update($couponId, ['is_active' => $isActive]);
    }

    public function countGlobalRedemptions(int $couponId): int
    {
        return (int) $this->redemptions->builder()
            ->select('COUNT(*) AS n')
            ->where('coupon_id', $couponId)
            ->get()
            ->getRowArray()['n'] ?? 0;
    }

    public function countUserRedemptions(int $couponId, int $userId): int
    {
        return (int) $this->redemptions->builder()
            ->select('COUNT(*) AS n')
            ->where('coupon_id', $couponId)
            ->where('buyer_id', $userId)
            ->get()
            ->getRowArray()['n'] ?? 0;
    }
}
