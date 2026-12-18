<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Enums;

/**
 * Payment attempt status machine (PAY-001; PRD §6.6; REA-MAP §4.6).
 *
 * Machine (SEPARATE from the order status machine — PRD §6.6):
 *
 *   initiated -> redirected | succeeded | failed | expired | cancelled
 *   redirected -> succeeded | failed | expired | cancelled
 *   succeeded | failed | expired | cancelled terminal
 *
 * 'succeeded' mirrors a VERIFIED provider confirmation (webhook or
 * reconciliation) — never the browser redirect, which only moves the
 * attempt to 'redirected'.
 *
 * The allowed-map is carried here (MAP) and enforced through
 * Common\State\TransitionGuard; transitions run ONLY through Payment
 * application commands — never direct column writes. Drift between the
 * map keys and the enum cases is locked by
 * Tests\Unit\Modules\Payment\PaymentMachineTest.
 *
 * @covers PAY-001 PAY-002
 */
enum PaymentAttemptStatus: string
{
    /** Created, awaiting the buyer's provider-session interaction. */
    case INITIATED = 'initiated';

    /** Buyer landed on the provider page (sandbox trigger/redirect mark). */
    case REDIRECTED = 'redirected';

    /** Terminal: provider-verified success (webhook/reconciliation). */
    case SUCCEEDED = 'succeeded';

    /** Terminal: provider reported failure (failed attempt). */
    case FAILED = 'failed';

    /** Terminal: payment window elapsed without confirmation. */
    case EXPIRED = 'expired';

    /** Terminal: buyer/support aborted the attempt. */
    case CANCELLED = 'cancelled';

    /**
     * Allowed-map consumed by TransitionGuard (from-status => [to-status]).
     *
     * Keys and values are plain status strings because TransitionGuard
     * works on string keys; terminal states map to empty lists so any
     * outgoing edge throws instead of silently passing. Drift against
     * the enum cases is locked by unit test.
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'initiated'  => ['redirected', 'succeeded', 'failed', 'expired', 'cancelled'],
        'redirected' => ['succeeded', 'failed', 'expired', 'cancelled'],
        'succeeded'  => [],
        'failed'     => [],
        'expired'    => [],
        'cancelled'  => [],
    ];

    /**
     * @return list<string> all case values (validation surface)
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /** Terminal states accept no outgoing edge (empty MAP bucket). */
    public function isTerminal(): bool
    {
        return self::MAP[$this->value] === [];
    }

    /**
     * States the reconciliation scan treats as confirmable: the attempt
     * is in flight (or already marked succeeded) and may still need a
     * verified transaction (PAY-006).
     */
    public function isReconcilable(): bool
    {
        return $this === self::INITIATED || $this === self::REDIRECTED || $this === self::SUCCEEDED;
    }
}
