<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Promotion;

use Modules\Promotion\Domain\Entities\Coupon;
use Tests\Support\Promotion\InMemoryCouponRedemptionRepository;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-PRO-03c): the coupon rules-update write path
 * never rewrites `is_active` — the activation flag belongs to the separate
 * SetCouponActive command alone. Before the fix `toRulesUpdateRow()`
 * returned the FULL insert row (is_active included), so an admin rules edit
 * racing a lifecycle toggle silently re-activated (or re-deactivated) the
 * coupon from a STALE read.
 *
 * @covers PM5-PRO-03
 */
final class UpdateCouponRulesTest extends TestCase
{
    public function testARuleUpdateNeverRewritesTheActiveFlag(): void
    {
        $coupon = Coupon::fromRow([
            'id'                => 7,
            'code'              => 'RULESONLY',
            'discount_type'     => 'fixed',
            'discount_value'   => 450,
            'usage_limit_global' => 10,
            'usage_limit_per_user' => 1,
            'min_cart_amount_minor' => null,
            'eligible_template_ids' => null,
            'starts_at'         => null,
            'ends_at'           => null,
            'is_active'         => 0, // deactivated coupon — the rules edit must not resurrect it
            'created_at'        => '2026-12-21 12:00:00',
            'updated_at'        => '2026-12-21 12:00:00',
        ]);

        // (1) The row the entity hands the repository carries the NINE
        // rule columns only — never is_active.
        self::assertArrayNotHasKey(
            'is_active',
            $coupon->toRulesUpdateRow(),
            'PM5-PRO-03(c): a rules-update row may never carry is_active — the flag belongs to SetCouponActive alone.',
        );
        self::assertArrayHasKey('code', $coupon->toRulesUpdateRow());
        self::assertArrayHasKey('discount_type', $coupon->toRulesUpdateRow());
        self::assertArrayHasKey('discount_value', $coupon->toRulesUpdateRow());
        self::assertArrayHasKey('usage_limit_global', $coupon->toRulesUpdateRow());
        self::assertArrayHasKey('usage_limit_per_user', $coupon->toRulesUpdateRow());
        self::assertArrayHasKey('min_cart_amount_minor', $coupon->toRulesUpdateRow());
        self::assertArrayHasKey('eligible_license_templates', $coupon->toRulesUpdateRow());
        self::assertArrayHasKey('starts_at', $coupon->toRulesUpdateRow());
        self::assertArrayHasKey('ends_at', $coupon->toRulesUpdateRow());

        // (2) The write the repository receives carries no is_active
        // either (the row above is what flows into updateRules).
        $spy = new RecordingCouponRepository(new \Tests\Support\Promotion\InMemoryCouponRepository());
        $spy->updateRules($coupon);

        self::assertArrayNotHasKey(
            'is_active',
            $spy->lastRulesRow,
            'the repository update payload carries no is_active',
        );
    }
}

/**
 * Lane double: WRAPS the in-memory repository (the fake is final — the
 * 530febb lesson), recording the row the entity produced for updateRules.
 */
final class RecordingCouponRepository implements \Modules\Promotion\Domain\Contracts\CouponRepositoryInterface
{
    /** @var array<string, mixed>|null */
    public ?array $lastRulesRow = null;

    public function __construct(private readonly \Tests\Support\Promotion\InMemoryCouponRepository $inner)
    {
    }

    public function findActiveByCode(string $code): ?Coupon
    {
        return $this->inner->findActiveByCode($code);
    }

    public function findByCode(string $code): ?Coupon
    {
        return $this->inner->findByCode($code);
    }

    public function find(int $couponId): ?Coupon
    {
        return $this->inner->find($couponId);
    }

    public function list(int $page, int $perPage): array
    {
        return $this->inner->list($page, $perPage);
    }

    public function insert(Coupon $coupon): Coupon
    {
        return $this->inner->insert($coupon);
    }

    public function updateRules(Coupon $coupon): void
    {
        $this->lastRulesRow = $coupon->toRulesUpdateRow();
    }

    public function updateActive(int $couponId, bool $isActive): void
    {
        $this->inner->updateActive($couponId, $isActive);
    }

    public function countGlobalRedemptions(int $couponId): int
    {
        return $this->inner->countGlobalRedemptions($couponId);
    }

    public function lockForUpdate(int $couponId): ?Coupon
    {
        return $this->inner->lockForUpdate($couponId);
    }

    public function countGlobalRedemptionsForUpdate(int $couponId): int
    {
        return $this->inner->countGlobalRedemptionsForUpdate($couponId);
    }

    public function countUserRedemptionsForUpdate(int $couponId, int $userId): int
    {
        return $this->inner->countUserRedemptionsForUpdate($couponId, $userId);
    }

    public function countUserRedemptions(int $couponId, int $userId): int
    {
        return $this->inner->countUserRedemptions($couponId, $userId);
    }
}
