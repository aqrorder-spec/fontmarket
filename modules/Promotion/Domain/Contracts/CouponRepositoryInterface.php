<?php

declare(strict_types=1);

namespace Modules\Promotion\Domain\Contracts;

use Modules\Promotion\Domain\Entities\Coupon;

/**
 * Coupon persistence contract (PRD §6.10; `coupons`).
 *
 * Implementations: Modules\Promotion\Infrastructure\Repositories\
 * DatabaseCouponRepository (CI4); unit lanes bind the in-memory fake
 * (Tests\Support\Promotion\InMemoryCouponRepository).
 *
 * @covers MKT-001 MKT-002
 */
interface CouponRepositoryInterface
{
    /**
     * Case-normalized lookup by typed code. Inactive coupons are
     * DELIBERATELY indistinguishable from unknown ones (returns null for
     * both — no coupon enumeration leak; the use case maps that to the
     * not_found refusal reason).
     */
    public function findActiveByCode(string $code): ?Coupon;

    /**
     * Case-normalized lookup including deactivated coupons (authoring
     * conflict check only — the UNIQUE code surface spans both states).
     */
    public function findByCode(string $code): ?Coupon;

    public function find(int $couponId): ?Coupon;

    /** @return list<Coupon> admin list page, newest first */
    public function list(int $page, int $perPage): array;

    public function insert(Coupon $coupon): Coupon;

    /**
     * Rules update path (admin); activation has its own command.
     */
    public function updateRules(Coupon $coupon): void;

    /**
     * Set is_active (admin lifecycle command path).
     */
    public function updateActive(int $couponId, bool $isActive): void;

    /** Live global redemption count for usage_limit_global. */
    public function countGlobalRedemptions(int $couponId): int;

    /** Live per-buyer redemption count for usage_limit_per_user. */
    public function countUserRedemptions(int $couponId, int $userId): int;
}
