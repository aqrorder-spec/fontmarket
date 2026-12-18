<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Enums;

/**
 * Refund status machine (PAY-007; PRD §6.6; REA-MAP §4.6).
 *
 * Machine: requested -> approved | processed | rejected;
 * approved -> processed | rejected; processed/rejected terminal.
 *
 * A refund is a SEPARATE transaction from the original movement: it gets
 * its own row, never deletes or rewrites the verified payment
 * transaction, and the Finance module (wave 5) derives the ledger
 * adjustment/reversal entry from the finance.refund_* events.
 *
 * @covers PAY-007
 */
enum RefundStatus: string
{
    /** Refund requested; awaiting provider response. */
    case REQUESTED = 'requested';

    /** Provider acknowledged the refund (money movement in flight). */
    case APPROVED = 'approved';

    /** Terminal: funds returned to the buyer. */
    case PROCESSED = 'processed';

    /** Terminal: provider (or policy) declined the refund. */
    case REJECTED = 'rejected';

    /**
     * Allowed-map consumed by TransitionGuard (from-status => [to-status]).
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'requested' => ['approved', 'processed', 'rejected'],
        'approved'  => ['processed', 'rejected'],
        'processed' => [],
        'rejected'  => [],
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
