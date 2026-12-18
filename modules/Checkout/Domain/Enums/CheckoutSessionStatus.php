<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Enums;

/**
 * Checkout session status machine (CHK-001..CHK-004; PRD §6.5; REA-MAP
 * §4.5).
 *
 * Mainline: initiated -> confirmed (order placed + payment initiated).
 * Branches: initiated -> abandoned (buyer-initiated or TTL expiry) | failed
 * (fatal initiation/confirm error); confirmed -> completed (payment-side
 * confirmation closes the lifecycle) | abandoned (payment window elapsed
 * without confirmation).
 *
 * The allowed-map is carried here (MAP) and enforced through
 * Common\State\TransitionGuard; transitions run ONLY inside the Checkout
 * application commands — never through direct column writes. Drift
 * between the map keys and the enum cases is locked by
 * Tests\Unit\Modules\Checkout\CheckoutSessionStatusTest.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
enum CheckoutSessionStatus: string
{
    /** Session created from a validated cart; awaiting buyer confirm. */
    case INITIATED = 'initiated';

    /** Order placed + payment initiated; awaiting provider confirmation. */
    case CONFIRMED = 'confirmed';

    /** Terminal: payment confirmed, lifecycle closed (Payment side drives it). */
    case COMPLETED = 'completed';

    /** Terminal: buyer gave up or the payment window (expires_at) elapsed. */
    case ABANDONED = 'abandoned';

    /** Terminal: fatal initiation/confirm failure (never retried in place). */
    case FAILED = 'failed';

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
        'initiated' => ['confirmed', 'abandoned', 'failed'],
        'confirmed' => ['completed', 'abandoned'],
        'completed' => [],
        'abandoned' => [],
        'failed'    => [],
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
     * Sessions still actionable by the buyer (the expiry scheduler scope).
     */
    public function isActionable(): bool
    {
        return $this === self::INITIATED || $this === self::CONFIRMED;
    }
}
