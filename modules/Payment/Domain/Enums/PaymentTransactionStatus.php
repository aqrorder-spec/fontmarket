<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Enums;

/**
 * Payment transaction status machine (PAY-003/PAY-004; PRD §6.6).
 *
 * Machine: pending -> verified | failed; verified/failed terminal.
 *
 * A transaction row records a provider-confirmed money movement:
 * 'verified' only after a signature-verified webhook (or a
 * reconciliation status inquiry) whose amount and currency matched the
 * order snapshot; 'failed' after a verified failure event. The row is
 * never rewritten afterwards — refunds live in their own table
 * (PAY-007).
 *
 * @covers PAY-003 PAY-004
 */
enum PaymentTransactionStatus: string
{
    /** Recorded but not yet provider-confirmed (reconciliation seed). */
    case PENDING = 'pending';

    /** Terminal: provider-verified success (amount/currency matched). */
    case VERIFIED = 'verified';

    /** Terminal: provider-verified failure. */
    case FAILED = 'failed';

    /**
     * Allowed-map consumed by TransitionGuard (from-status => [to-status]).
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'pending'  => ['verified', 'failed'],
        'verified' => [],
        'failed'   => [],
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
}
