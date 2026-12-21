<?php

declare(strict_types=1);

namespace Modules\Promotion\Domain\Entities;

use InvalidArgumentException;

/**
 * One coupon redemption fact (PRD §6.10; `coupon_redemptions` row) —
 * written INSIDE the Checkout confirm transaction through the frozen
 * recorder seam, UNIQUE on order_id (one coupon per order, idempotent
 * replays).
 *
 * The row carries the coupon snapshot + discount share AT REDEMPTION
 * TIME — the usage ledger and the order snapshot stay consistent even if
 * the admin edits the coupon rules afterwards (orders are immutable
 * money records; CHK-003 discipline).
 *
 * @covers MKT-002 MKT-004
 */
final class CouponRedemption
{
    /**
     * @param int              $id               row id (null pre-insert)
     * @param int              $couponId         coupons.id
     * @param int              $orderId          orders.id (UNIQUE — idempotence)
     * @param int              $buyerId          users.id (per-user usage counting)
     * @param string           $codeSnapshot     coupon code at redemption time
     * @param int              $discountMinor    discount share applied to the order
     * @param string           $couponSnapshot   JSON rules snapshot at redemption time
     * @param string|null      $createdAt
     */
    private function __construct(
        public readonly ?int $id,
        public readonly int $couponId,
        public readonly int $orderId,
        public readonly int $buyerId,
        public readonly string $codeSnapshot,
        public readonly int $discountMinor,
        public readonly string $couponSnapshot,
        public readonly ?string $createdAt,
    ) {
        if ($couponId < 1 || $orderId < 1 || $buyerId < 1) {
            throw new InvalidArgumentException('Coupon redemption requires valid coupon, order and buyer ids.');
        }

        if ($codeSnapshot === '' || $discountMinor < 0) {
            throw new InvalidArgumentException('Coupon redemption requires a code snapshot and a non-negative discount.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            couponId: (int) ($row['coupon_id'] ?? 0),
            orderId: (int) ($row['order_id'] ?? 0),
            buyerId: (int) ($row['buyer_id'] ?? 0),
            codeSnapshot: (string) ($row['code_snapshot'] ?? ''),
            discountMinor: (int) ($row['discount_minor'] ?? 0),
            couponSnapshot: (string) ($row['coupon_snapshot'] ?? '{}'),
            createdAt: $row['created_at'] ?? null,
        );
    }

    /**
     * CI4 4.7 DataConverter seam (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    public static function record(
        int $couponId,
        int $orderId,
        int $buyerId,
        string $codeSnapshot,
        int $discountMinor,
        string $couponSnapshotJson,
    ): self {
        return new self(
            id: null,
            couponId: $couponId,
            orderId: $orderId,
            buyerId: $buyerId,
            codeSnapshot: $codeSnapshot,
            discountMinor: $discountMinor,
            couponSnapshot: $couponSnapshotJson,
            createdAt: null,
        );
    }
}
