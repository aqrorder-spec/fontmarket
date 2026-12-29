<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Tx\AtomicTransaction;
use Modules\Promotion\Domain\Contracts\CouponRepositoryInterface;
use Modules\Promotion\Domain\Entities\Coupon;
use Modules\Promotion\Domain\Enums\DiscountType;
use Modules\Promotion\Domain\Exceptions\DuplicateCoupon;
use RuntimeException;

/**
 * Update a coupon's rules (MKT admin surface; PROMOTIONS_COUPONS_MANAGE).
 *
 * Editing is allowed while a coupon is live — every ORDER already placed
 * carries its immutable coupon snapshot (CHK-003 discipline), so rule
 * edits only affect FUTURE redemptions; the redemption ledger rows
 * keep their own purchase-time snapshots.
 *
 * @covers MKT-001
 */
final class UpdateCoupon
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
     * @throws RuntimeException             unknown coupon id
     * @throws DuplicateCoupon             code changed onto an existing one
     * @throws \InvalidArgumentException   invalid shape (entity floor)
     */
    public function handle(
        ActorContext $actor,
        int $couponId,
        string $code,
        DiscountType $discountType,
        int $discountValue,
        ?int $usageLimitGlobal,
        ?int $usageLimitPerUser,
        ?int $minCartAmountMinor,
        ?array $eligibleTemplateIds,
        ?string $startsAt,
        ?string $endsAt,
    ): void {
        Authorizer::forActor($actor)->requirePermission(Permissions::PROMOTIONS_COUPONS_MANAGE);

        $current = $this->coupons->find($couponId);

        if ($current === null) {
            throw new RuntimeException(sprintf('Coupon %d not found.', $couponId));
        }

        $code = strtoupper(trim($code));

        $conflict = $this->coupons->findByCode($code);

        if ($conflict !== null && (int) $conflict->id !== $couponId) {
            throw DuplicateCoupon::codeTaken($code);
        }

        $updated = Coupon::draft(
            $code,
            $discountType,
            $discountValue,
            $usageLimitGlobal,
            $usageLimitPerUser,
            $minCartAmountMinor,
            $eligibleTemplateIds,
            $startsAt,
            $endsAt,
            $current->isActive,
        );

        // PM5-REM-02 (PM-AUD-05 PM5-PRO-04f): the rules write and its audit
        // row run under the AtomicTransaction boundary (TXN-001 — the
        // bare transBegin/transCommit pair is gone).
        AtomicTransaction::run(
            'promotion.update_coupon#' . $couponId,
            function () use ($couponId, $updated, $code, $discountType, $discountValue, $actor): void {
                $this->coupons->updateRules($updated->withId($couponId));

                $this->audit->record(
                    'promotion.coupon_updated',
                    'coupon',
                    $couponId,
                    [
                        'code'           => $code,
                        'discount_type'  => $discountType->value,
                        'discount_value' => $discountValue,
                        'correlation_id' => $actor->correlationId,
                    ],
                );
            },
        );
    }

}
