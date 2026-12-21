<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Entities;

use InvalidArgumentException;
use Modules\Order\Domain\Enums\OrderStatus;

/**
 * Order aggregate root (PAY-001; PRD §10.7 orders row).
 *
 * Money and identity columns are IMMUTABLE after insert (CHK-003: the
 * committed snapshot never changes; only status and the paid_at timestamp
 * mutate, through OrderStatusMutationInterface exclusively). Pure PHP (no
 * CI4 dependencies) per the module layering; persistence lives in the
 * repository implementations.
 *
 * @covers PAY-001 CHK-003
 */
final class Order
{
    /**
     * @param string      $orderNumber              public "FM-..." reference
     * @param int         $buyerId                  buyer user id (snapshot)
     * @param string      $statusValue              OrderStatus value
     * @param string      $currency                 ISO-4217 for every minor amount
     * @param int         $subtotalMinor            sum(line unit_price * quantity)
     * @param int         $discountMinor            order-level discount share
     * @param int         $feeMinor                 platform fee share (FIN-001 basis)
     * @param int         $taxMinor                 tax share (DEC-008: 0 default)
     * @param int         $totalMinor               subtotal - discount + fee + tax
     * @param string      $idempotencyKey           UNIQUE checkout idempotency key (CHK-004)
     * @param string|null $commissionConfigSnapshot JSON config snapshot (NULL until Checkout fills; FIN-001)
     * @param string|null $couponSnapshot           JSON promo rules snapshot (PRD §6.10 —
     *                                                  written once by the placement path; NULL = no coupon)
     * @param string|null $placedAt                 placement timestamp (alias of created_at)
     * @param string|null $paidAt                   provider confirmation timestamp
     */
    private function __construct(
        public readonly ?int $id,
        public readonly string $orderNumber,
        public readonly int $buyerId,
        public readonly string $statusValue,
        public readonly string $currency,
        public readonly int $subtotalMinor,
        public readonly int $discountMinor,
        public readonly int $feeMinor,
        public readonly int $taxMinor,
        public readonly int $totalMinor,
        public readonly string $idempotencyKey,
        public readonly ?string $commissionConfigSnapshot,
        public readonly ?string $couponSnapshot,
        public readonly ?string $placedAt,
        public readonly ?string $paidAt,
    ) {
        if ($this->subtotalMinor < 0 || $this->discountMinor < 0 || $this->feeMinor < 0
            || $this->taxMinor < 0 || $this->totalMinor < 0
        ) {
            throw new InvalidArgumentException('Order money fields must be non-negative minor units.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            orderNumber: (string) ($row['order_number'] ?? ''),
            buyerId: (int) ($row['buyer_id'] ?? 0),
            statusValue: (string) ($row['status'] ?? OrderStatus::PENDING_PAYMENT->value),
            currency: (string) ($row['currency'] ?? ''),
            subtotalMinor: (int) ($row['subtotal_minor'] ?? 0),
            discountMinor: (int) ($row['discount_minor'] ?? 0),
            feeMinor: (int) ($row['fee_minor'] ?? 0),
            taxMinor: (int) ($row['tax_minor'] ?? 0),
            totalMinor: (int) ($row['total_minor'] ?? 0),
            idempotencyKey: (string) ($row['idempotency_key'] ?? ''),
            commissionConfigSnapshot: isset($row['commission_config_snapshot']) && $row['commission_config_snapshot'] !== null
                ? (string) $row['commission_config_snapshot']
                : null,
            couponSnapshot: isset($row['coupon_snapshot']) && $row['coupon_snapshot'] !== null
                ? (string) $row['coupon_snapshot']
                : null,
            placedAt: isset($row['placed_at']) && $row['placed_at'] !== null ? (string) $row['placed_at'] : null,
            paidAt: isset($row['paid_at']) && $row['paid_at'] !== null ? (string) $row['paid_at'] : null,
        );
    }

    /**
     * CI4 model rehydration seam (returnType = Order::class).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * New order aggregate at placement time (status: pending_payment,
     * no paid_at). Commission config snapshot stays NULL until the Checkout
     * module fills it (FIN-001; kept out of this branch's flows).
     */
    public static function place(
        string $orderNumber,
        int $buyerId,
        string $currency,
        int $subtotalMinor,
        int $discountMinor,
        int $feeMinor,
        int $taxMinor,
        int $totalMinor,
        string $idempotencyKey,
        string $placedAt,
        ?string $couponSnapshot = null,
    ): self {
        return new self(
            null,
            $orderNumber,
            $buyerId,
            OrderStatus::PENDING_PAYMENT->value,
            $currency,
            $subtotalMinor,
            $discountMinor,
            $feeMinor,
            $taxMinor,
            $totalMinor,
            $idempotencyKey,
            null,
            $couponSnapshot,
            $placedAt,
            null,
        );
    }

    public function statusValue(): string
    {
        return $this->statusValue;
    }

    public function status(): OrderStatus
    {
        return OrderStatus::from($this->statusValue);
    }

    /**
     * State-machine move (ONLY path to a new status; money/identity frozen).
     * The caller must already have passed TransitionGuard::assert() — this
     * method re-checks the enum shape only, never invents edges.
     */
    public function withStatus(OrderStatus $to, ?string $paidAt = null): self
    {
        return new self(
            $this->id,
            $this->orderNumber,
            $this->buyerId,
            $to->value,
            $this->currency,
            $this->subtotalMinor,
            $this->discountMinor,
            $this->feeMinor,
            $this->taxMinor,
            $this->totalMinor,
            $this->idempotencyKey,
            $this->commissionConfigSnapshot,
            $this->couponSnapshot,
            $this->placedAt,
            $to === OrderStatus::PAID ? ($paidAt ?? $this->paidAt) : $this->paidAt,
        );
    }

    /**
     * Insert payload (explicit columns; created_at/updated_at are
     * framework-managed timestamps).
     *
     * @return array<string, string|int|null>
     */
    public function toInsertRow(): array
    {
        return [
            'order_number'               => $this->orderNumber,
            'buyer_id'                    => $this->buyerId,
            'status'                      => $this->statusValue,
            'currency'                    => $this->currency,
            'subtotal_minor'              => $this->subtotalMinor,
            'discount_minor'              => $this->discountMinor,
            'fee_minor'                   => $this->feeMinor,
            'tax_minor'                   => $this->taxMinor,
            'total_minor'                 => $this->totalMinor,
            'idempotency_key'             => $this->idempotencyKey,
            'commission_config_snapshot'  => $this->commissionConfigSnapshot,
            'coupon_snapshot'             => $this->couponSnapshot,
            'placed_at'                   => $this->placedAt,
            'paid_at'                     => $this->paidAt,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'                         => $this->id,
            'order_number'              => $this->orderNumber,
            'buyer_id'                   => $this->buyerId,
            'status'                     => $this->statusValue,
            'currency'                   => $this->currency,
            'subtotal_minor'             => $this->subtotalMinor,
            'discount_minor'             => $this->discountMinor,
            'fee_minor'                  => $this->feeMinor,
            'tax_minor'                  => $this->taxMinor,
            'total_minor'                => $this->totalMinor,
            'idempotency_key'            => $this->idempotencyKey,
            'commission_config_snapshot' => $this->commissionConfigSnapshot,
            'coupon_snapshot'            => $this->couponSnapshot,
            'placed_at'                  => $this->placedAt,
            'paid_at'                    => $this->paidAt,
        ];
    }
}
