<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Enums;

/**
 * Order status machine (PAY-001; PRD §6.6; REA-MAP §4.6).
 *
 * Mainline: pending_payment -> paid -> fulfilled -> completed.
 * Payment-window branches: pending_payment -> expired | cancelled |
 * payment_failed. Post-payment branches: paid -> partially_refunded |
 * refunded | disputed; partially_refunded -> refunded completes a refund
 * flow; fulfilled -> completed closes the fulfillment lifecycle.
 *
 * The allowed-map is carried here (MAP) and enforced through
 * Common\State\TransitionGuard; transitions run ONLY through
 * MutateOrderStatus (the frozen OrderStatusMutationInterface seam) — never
 * through direct column writes. Actor permission for a given edge belongs
 * to the CALLING module (invariant 12); the guard here validates current
 * state. Drift between the map keys and the enum cases is locked by
 * Tests\Unit\Modules\Order\OrderStatusTest.
 *
 * @covers PAY-001 CHK-003
 */
enum OrderStatus: string
{
    /** Placed, awaiting provider confirmation inside the payment window. */
    case PENDING_PAYMENT = 'pending_payment';

    /** Provider confirmed; entitlement issuance + fulfillment window. */
    case PAID = 'paid';

    /** Entitlements issued (License part 3 called markFulfilled). */
    case FULFILLED = 'fulfilled';

    /** Terminal: all funds returned. */
    case REFUNDED = 'refunded';

    /** Terminal success: fulfillment lifecycle closed (manual/policy). */
    case COMPLETED = 'completed';

    /** Terminal: payment window elapsed without confirmation. */
    case EXPIRED = 'expired';

    /** Terminal: buyer/support cancelled before confirmation. */
    case CANCELLED = 'cancelled';

    /** Terminal: the failed attempt ended the order's payment window. */
    case PAYMENT_FAILED = 'payment_failed';

    /** Chargeback opened; provider-dependent resolution applies. */
    case DISPUTED = 'disputed';

    /** Some (not all) funds returned; may still complete to refunded. */
    case PARTIALLY_REFUNDED = 'partially_refunded';

    /**
     * Allowed-map consumed by TransitionGuard (from-status => [to-status]).
     *
     * Keys and values are plain status strings because TransitionGuard
     * works on string keys; terminal states map to empty lists so any
     * outgoing edge throws instead of silently passing. Drift against the
     * enum cases is locked by unit test.
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'pending_payment'    => ['paid', 'expired', 'cancelled', 'payment_failed'],
        'paid'               => ['fulfilled', 'completed', 'partially_refunded', 'refunded', 'disputed'],
        'fulfilled'          => ['completed'],
        'refunded'           => [],
        'completed'          => [],
        'expired'            => [],
        'cancelled'          => [],
        'payment_failed'     => [],
        'disputed'           => [],
        'partially_refunded' => ['refunded'],
    ];

    /**
     * @return list<string> all case values (validation surface)
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Terminal states accept no outgoing edge (empty MAP bucket).
     */
    public function isTerminal(): bool
    {
        return self::MAP[$this->value] === [];
    }

    /**
     * State the order sits in while awaiting provider confirmation (the
     * payment-window scope of the expiry scheduler).
     */
    public function awaitsPayment(): bool
    {
        return $this === self::PENDING_PAYMENT;
    }

    /**
     * States from which the buyer is entitled to the purchased goods
     * (paid = issued in progress, fulfilled/completed = done).
     */
    public function isFulfillmentScope(): bool
    {
        return $this === self::PAID || $this === self::FULFILLED || $this === self::COMPLETED;
    }
}
