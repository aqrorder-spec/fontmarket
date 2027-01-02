<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Entities;

use InvalidArgumentException;
use Modules\Checkout\Config\CheckoutRules;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Tax\Domain\TaxPolicy;

/**
 * Checkout session aggregate root (CHK-001..004; PRD §6.5, §10.7
 * `checkout_sessions` row).
 *
 * The initiation-time cart snapshot (JSON string), the money block and the
 * identity columns are IMMUTABLE after insert — the recorded initiation is
 * a fact; the AUTHORITATIVE purchase snapshot is recomputed live at
 * confirm time and lives on the ORDER (CHK-002/CHK-003 discipline). Only
 * status, order_id, payment_attempt_ref, coupon_code, discount_minor,
 * total_minor and updated_at mutate after insert — the coupon-apply lane
 * (MKT) being the one money exception: attaching/removing a coupon
 * re-derives the session's DISPLAY totals from the stored snapshot
 * subtotal, exclusively through the repository's two dedicated methods
 * (updateCoupon/clearCoupon); the confirm path always re-prices live
 * regardless (CHK-002).
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering;
 * persistence lives in the repository implementations.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CheckoutSession
{
    /**
     * @param string      $sessionRef          public "CO-<OpaqueId>" reference (server-generated)
     * @param int         $buyerId             buyer user id (session-scoped actor, never client input)
     * @param string      $cartSnapshot        JSON of the validated cart view at initiation
     * @param string      $currency           ISO-4217 for every minor amount on this session
     * @param int         $subtotalMinor       sum(active line totals) at initiation (informational)
     * @param int         $discountMinor       discount share at initiation (0 default; DEC-010 TBD)
     * @param int         $feeMinor            fee share at initiation (0 default; DEC-010 TBD)
     * @param int         $taxMinor            tax share at initiation (the owner-supplied 11% rate, D17-BUILD-01)
     * @param int         $totalMinor          subtotal - discount + fee + tax at initiation
     * @param string      $statusValue         CheckoutSessionStatus value
     * @param string      $idempotencyKey      UNIQUE initiation key (CHK-004; doubles as the
     *                                         PlaceOrder idempotency key at confirm)
     * @param int|null    $orderId             order placed at confirm (null until then)
     * @param string|null $paymentAttemptRef   latest payment attempt reference (null until confirm)
     * @param string|null $couponCode          coupon code attached by the buyer (null until apply)
     * @param string|null $expiresAt           payment-window TTL anchor (storage datetime string)
     */
    private function __construct(
        public readonly ?int $id,
        public readonly string $sessionRef,
        public readonly int $buyerId,
        public readonly string $cartSnapshot,
        public readonly string $currency,
        public readonly int $subtotalMinor,
        public readonly int $discountMinor,
        public readonly int $feeMinor,
        public readonly int $taxMinor,
        public readonly int $totalMinor,
        public readonly string $statusValue,
        public readonly string $idempotencyKey,
        public readonly ?int $orderId,
        public readonly ?string $paymentAttemptRef,
        public readonly ?string $couponCode,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?string $expiresAt,
    ) {
        if ($this->subtotalMinor < 0 || $this->discountMinor < 0 || $this->feeMinor < 0
            || $this->taxMinor < 0 || $this->totalMinor < 0
        ) {
            throw new InvalidArgumentException('Checkout session money fields must be non-negative minor units.');
        }

        if ($this->discountMinor > $this->subtotalMinor) {
            throw new InvalidArgumentException('Checkout session discount cannot exceed the subtotal.');
        }

        if ($this->sessionRef === '' || $this->idempotencyKey === '') {
            throw new InvalidArgumentException('Checkout session requires a session ref and an idempotency key.');
        }
    }

    /**
     * Repository hydration seam (::fromRow, CONVENTIONS.md DTO naming).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            sessionRef: (string) ($row['session_ref'] ?? ''),
            buyerId: (int) ($row['buyer_id'] ?? 0),
            cartSnapshot: (string) ($row['cart_snapshot'] ?? 'null'),
            currency: (string) ($row['currency'] ?? ''),
            subtotalMinor: (int) ($row['subtotal_minor'] ?? 0),
            discountMinor: (int) ($row['discount_minor'] ?? 0),
            feeMinor: (int) ($row['fee_minor'] ?? 0),
            taxMinor: (int) ($row['tax_minor'] ?? 0),
            totalMinor: (int) ($row['total_minor'] ?? 0),
            statusValue: (string) ($row['status'] ?? CheckoutSessionStatus::INITIATED->value),
            idempotencyKey: (string) ($row['idempotency_key'] ?? ''),
            orderId: isset($row['order_id']) && $row['order_id'] !== null ? (int) $row['order_id'] : null,
            paymentAttemptRef: isset($row['payment_attempt_ref']) && $row['payment_attempt_ref'] !== null
                ? (string) $row['payment_attempt_ref']
                : null,
            couponCode: isset($row['coupon_code']) && $row['coupon_code'] !== null
                ? (string) $row['coupon_code']
                : null,
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
            expiresAt: $row['expires_at'] ?? null,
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

    /**
     * Fresh session at initiation time (status: initiated, no order, no
     * payment attempt). The money block is the SERVER-computed snapshot of
     * the validated cart at initiation — informational only; confirm
     * always re-prices live (CHK-002).
     */
    public static function initiate(
        string $sessionRef,
        int $buyerId,
        string $cartSnapshot,
        string $currency,
        int $subtotalMinor,
        int $discountMinor,
        int $feeMinor,
        int $taxMinor,
        int $totalMinor,
        string $idempotencyKey,
        ?string $expiresAt,
    ): self {
        return new self(
            null,
            $sessionRef,
            $buyerId,
            $cartSnapshot,
            $currency,
            $subtotalMinor,
            $discountMinor,
            $feeMinor,
            $taxMinor,
            $totalMinor,
            CheckoutSessionStatus::INITIATED->value,
            $idempotencyKey,
            null,
            null,
            null,
            null,
            null,
            $expiresAt,
        );
    }

    public function statusValue(): string
    {
        return $this->statusValue;
    }

    public function status(): CheckoutSessionStatus
    {
        return CheckoutSessionStatus::from($this->statusValue);
    }

    /**
     * State-machine move (ONLY path to a new status; the money block and
     * identity columns are frozen). The caller must already have passed
     * TransitionGuard::assert() — this method re-checks the enum shape
     * only, never invents edges.
     */
    public function withStatus(CheckoutSessionStatus $to): self
    {
        return new self(
            $this->id,
            $this->sessionRef,
            $this->buyerId,
            $this->cartSnapshot,
            $this->currency,
            $this->subtotalMinor,
            $this->discountMinor,
            $this->feeMinor,
            $this->taxMinor,
            $this->totalMinor,
            $to->value,
            $this->idempotencyKey,
            $this->orderId,
            $this->paymentAttemptRef,
            $this->couponCode,
            $this->createdAt,
            $this->updatedAt,
            $this->expiresAt,
        );
    }

    /**
     * Coupon-attach move (MKT-001; apply lane ONLY — initiated status):
     * store the validated code and re-derive the session display totals
     * from the SNAPSHOT subtotal (informational; confirm re-prices live
     * regardless — CHK-002).
     */
    public function withCoupon(string $couponCode, int $discountMinor): self
    {
        // D17-BUILD-01 (DEC-026): the DISPLAY tax follows the new paid
        // base — the stored initiation tax was computed on the pre-coupon
        // base and would go stale here (the confirm-time compute governs
        // the locked order value).
        $taxMinor = TaxPolicy::taxMinorFor($this->subtotalMinor - $discountMinor);

        return new self(
            $this->id,
            $this->sessionRef,
            $this->buyerId,
            $this->cartSnapshot,
            $this->currency,
            $this->subtotalMinor,
            $discountMinor,
            $this->feeMinor,
            $taxMinor,
            $this->subtotalMinor - $discountMinor + $this->feeMinor + $taxMinor,
            $this->statusValue,
            $this->idempotencyKey,
            $this->orderId,
            $this->paymentAttemptRef,
            $couponCode,
            $this->createdAt,
            $this->updatedAt,
            $this->expiresAt,
        );
    }

    /**
     * Coupon-detach move (apply lane ONLY): reset the discount share to
     * the no-promotion default and re-derive the display total.
     */
    public function withoutCoupon(): self
    {
        // D17-BUILD-01: same coherence — the no-coupon display tax on the
        // full base.
        $taxMinor = TaxPolicy::taxMinorFor($this->subtotalMinor);

        return new self(
            $this->id,
            $this->sessionRef,
            $this->buyerId,
            $this->cartSnapshot,
            $this->currency,
            $this->subtotalMinor,
            CheckoutRules::DISCOUNT_MINOR_DEFAULT,
            $this->feeMinor,
            $taxMinor,
            $this->subtotalMinor + $this->feeMinor + $taxMinor,
            $this->statusValue,
            $this->idempotencyKey,
            $this->orderId,
            $this->paymentAttemptRef,
            null,
            $this->createdAt,
            $this->updatedAt,
            $this->expiresAt,
        );
    }

    /**
     * Decoded initiation-time cart snapshot (associative array; the raw
     * JSON string is the storage shape).
     *
     * @return array<string, mixed>
     */
    public function decodedSnapshot(): array
    {
        $decoded = json_decode($this->cartSnapshot, true);

        return is_array($decoded) ? $decoded : [];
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
            'session_ref'          => $this->sessionRef,
            'buyer_id'              => $this->buyerId,
            'cart_snapshot'        => $this->cartSnapshot,
            'currency'             => $this->currency,
            'subtotal_minor'       => $this->subtotalMinor,
            'discount_minor'       => $this->discountMinor,
            'fee_minor'            => $this->feeMinor,
            'tax_minor'            => $this->taxMinor,
            'total_minor'          => $this->totalMinor,
            'status'               => $this->statusValue,
            'idempotency_key'      => $this->idempotencyKey,
            'order_id'             => $this->orderId,
            'payment_attempt_ref'  => $this->paymentAttemptRef,
            'coupon_code'          => $this->couponCode,
            'expires_at'           => $this->expiresAt,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload (snapshot stays
     *                               a JSON string; readers decode via
     *                               decodedSnapshot()).
     */
    public function toArray(): array
    {
        return [
            'id'                   => $this->id,
            'session_ref'          => $this->sessionRef,
            'buyer_id'             => $this->buyerId,
            'currency'             => $this->currency,
            'subtotal_minor'       => $this->subtotalMinor,
            'discount_minor'       => $this->discountMinor,
            'fee_minor'            => $this->feeMinor,
            'tax_minor'            => $this->taxMinor,
            'total_minor'          => $this->totalMinor,
            'status'               => $this->statusValue,
            'idempotency_key'      => $this->idempotencyKey,
            'order_id'             => $this->orderId,
            'payment_attempt_ref'  => $this->paymentAttemptRef,
            'coupon_code'          => $this->couponCode,
            'created_at'           => $this->createdAt,
            'updated_at'           => $this->updatedAt,
            'expires_at'           => $this->expiresAt,
        ];
    }
}
