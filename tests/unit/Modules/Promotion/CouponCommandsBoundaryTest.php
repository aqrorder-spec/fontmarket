<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Promotion;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Modules\Promotion\Application\Commands\CreateCoupon;
use Modules\Promotion\Application\Commands\SetCouponActive;
use Modules\Promotion\Application\Commands\UpdateCoupon;
use Modules\Promotion\Domain\Enums\DiscountType;
use Modules\Promotion\Infrastructure\Models\CouponModel;
use Modules\Promotion\Infrastructure\Models\CouponRedemptionModel;
use Modules\Promotion\Infrastructure\Repositories\DatabaseCouponRepository;
use RuntimeException;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-PRO-04f): the three coupon commands run
 * their business write and their audit row under ONE AtomicTransaction
 * boundary (TXN-001 discipline — the bare transBegin/transCommit pairs are
 * replaced): a failing audit write rolls the business write back, on the
 * REAL repository over the shared tests database.
 *
 * @covers PM5-PRO-04
 */
final class CouponCommandsBoundaryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Promotion';

    private const CODE = 'BOUNDFENCE';

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function testAFailedAuditRowRollsTheCreateBack(): void
    {
        try {
            $this->create(new ThrowingCouponAuditWriter())->handle(
                $this->admin(),
                self::CODE,
                DiscountType::PERCENTAGE,
                10,
                null,
                null,
                null,
                null,
                null,
                null,
                true,
            );
            self::fail('The failing audit write must roll the create back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        self::assertSame(
            0,
            db()->table('coupons')->where('code', self::CODE)->countAllResults(),
            'PM5-PRO-04(f): no coupon row lands when its audit row cannot.',
        );
    }

    public function testAFailedAuditRowRollsTheRulesUpdateBack(): void
    {
        $couponId = $this->stageCoupon();

        try {
            $this->update(new ThrowingCouponAuditWriter())->handle(
                $this->admin(),
                $couponId,
                self::CODE,
                DiscountType::PERCENTAGE,
                25,
                null,
                null,
                null,
                null,
                null,
                null,
            );
            self::fail('The failing audit write must roll the update back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $row = db()->table('coupons')->where('id', $couponId)->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('10', (string) $row['discount_value'], 'the rules update never landed without its audit row.');
        self::assertSame('1', (string) $row['is_active'], 'PM5-PRO-03(c): the rules update never rewrites is_active either.');
    }

    public function testAFailedAuditRowRollsTheActivationBack(): void
    {
        $couponId = $this->stageCoupon();

        try {
            (new SetCouponActive($this->coupons(), new ThrowingCouponAuditWriter()))->handle($this->admin(), $couponId, false);
            self::fail('The failing audit write must roll the activation back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $row = db()->table('coupons')->where('id', $couponId)->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('1', (string) $row['is_active'], 'the deactivation never landed without its audit row.');
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    private function create(AuditWriterInterface $audit): CreateCoupon
    {
        return new CreateCoupon($this->coupons(), $audit);
    }

    private function update(AuditWriterInterface $audit): UpdateCoupon
    {
        return new UpdateCoupon($this->coupons(), $audit);
    }

    private function coupons(): DatabaseCouponRepository
    {
        return new DatabaseCouponRepository(
            model(CouponModel::class),
            model(CouponRedemptionModel::class),
        );
    }

    private function stageCoupon(): int
    {
        db()->table('coupons')->insert([
            'code'           => self::CODE,
            'discount_type'  => 'percentage',
            'discount_value' => 10,
            'is_active'      => 1,
            'created_at'     => '2026-12-29 12:00:00',
            'updated_at'     => '2026-12-29 12:00:00',
        ]);

        return (int) db()->insertID();
    }

    private function admin(): ActorContext
    {
        return new ActorContext(
            1,
            'admin@example.test',
            ['admin'],
            [Permissions::PROMOTIONS_COUPONS_MANAGE],
            'req_coupon_boundary',
        );
    }
}

final class ThrowingCouponAuditWriter implements AuditWriterInterface
{
    public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
    {
        throw new RuntimeException('audit_logs insert failed (boundary lane)');
    }
}
