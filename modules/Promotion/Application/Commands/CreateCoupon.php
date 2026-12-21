<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Modules\Promotion\Domain\Contracts\CouponRepositoryInterface;
use Modules\Promotion\Domain\Entities\Coupon;
use Modules\Promotion\Domain\Enums\DiscountType;
use Modules\Promotion\Domain\Exceptions\DuplicateCoupon;

/**
 * Create a coupon (MKT admin surface; PROMOTIONS_COUPONS_MANAGE —
 * admin only per docs/permission-matrix.md).
 *
 * @covers MKT-001
 */
final class CreateCoupon
{
    public function __construct(
        private readonly CouponRepositoryInterface $coupons,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param list<int>|null $eligibleTemplateIds
     *
     * @throws AuthorizationDeniedException missing PROMOTIONS_COUPONS_MANAGE
     * @throws DuplicateCoupon              code already used
     * @throws \InvalidArgumentException  invalid shape (entity floor)
     *
     * @return int created coupon id
     */
    public function handle(
        ActorContext $actor,
        string $code,
        DiscountType $discountType,
        int $discountValue,
        ?int $usageLimitGlobal,
        ?int $usageLimitPerUser,
        ?int $minCartAmountMinor,
        ?array $eligibleTemplateIds,
        ?string $startsAt,
        ?string $endsAt,
        bool $isActive = true,
    ): int {
        Authorizer::forActor($actor)->requirePermission(Permissions::PROMOTIONS_COUPONS_MANAGE);

        $code = strtoupper(trim($code));

        if ($this->coupons->findByCode($code) !== null) {
            throw DuplicateCoupon::codeTaken($code);
        }

        $coupon = Coupon::draft(
            $code,
            $discountType,
            $discountValue,
            $usageLimitGlobal,
            $usageLimitPerUser,
            $minCartAmountMinor,
            $eligibleTemplateIds,
            $startsAt,
            $endsAt,
            $isActive,
        );

        $db = db_connect();
        $db->transBegin();

        try {
            $stored = $this->coupons->insert($coupon);

            $this->audit->record(
                'promotion.coupon_created',
                'coupon',
                (int) $stored->id,
                [
                    'code'           => $stored->code,
                    'discount_type'  => $stored->discountType->value,
                    'discount_value' => $stored->discountValue,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            $db->transCommit();

            return (int) $stored->id;
        } catch (\Throwable $exception) {
            $db->transRollback();
            throw $exception;
        }
    }
}
