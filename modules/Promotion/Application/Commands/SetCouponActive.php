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
use RuntimeException;

/**
 * Flip the coupon activation switch (MKT admin surface;
 * PROMOTIONS_COUPONS_MANAGE) — an inactive coupon evaluates as
 * not_found at checkout (no enumeration leak), existing redemption
 * snapshots are untouched.
 *
 * @covers MKT-001
 */
final class SetCouponActive
{
    public function __construct(
        private readonly CouponRepositoryInterface $coupons,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing PROMOTIONS_COUPONS_MANAGE
     * @throws RuntimeException             unknown coupon id
     */
    public function handle(ActorContext $actor, int $couponId, bool $isActive): void
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::PROMOTIONS_COUPONS_MANAGE);

        $current = $this->coupons->find($couponId);

        if ($current === null) {
            throw new RuntimeException(sprintf('Coupon %d not found.', $couponId));
        }

        // PM5-REM-02 (PM-AUD-05 PM5-PRO-04f): the flag write and its audit
        // row run under the AtomicTransaction boundary (TXN-001 — the
        // bare transBegin/transCommit pair is gone).
        AtomicTransaction::run(
            'promotion.set_coupon_active#' . $couponId,
            function () use ($couponId, $isActive, $current, $actor): void {
                $this->coupons->updateActive($couponId, $isActive);

                $this->audit->record(
                    $isActive ? 'promotion.coupon_activated' : 'promotion.coupon_deactivated',
                    'coupon',
                    $couponId,
                    [
                        'code'           => $current->code,
                        'correlation_id' => $actor->correlationId,
                    ],
                );
            },
        );
    }
}
