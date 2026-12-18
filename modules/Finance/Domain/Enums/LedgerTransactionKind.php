<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Enums;

use InvalidArgumentException;

/**
 * Ledger transaction kinds (FIN-001..003, PRD §6.9). Plain string consts —
 * kinds classify append rows; they carry no state machine (invariant 9:
 * append-only, corrections are 'reversal' transactions, never edits).
 *
 * @covers FIN-001 FIN-002 FIN-003 FIN-004
 */
final class LedgerTransactionKind
{
    public const ORDER_SETTLEMENT  = 'order_settlement';
    public const REFUND_ADJUSTMENT = 'refund_adjustment';
    public const PAYOUT            = 'payout';
    public const REVERSAL          = 'reversal';
    public const ADJUSTMENT        = 'adjustment';

    /** @return list<string> */
    public const ALL = [
        self::ORDER_SETTLEMENT,
        self::REFUND_ADJUSTMENT,
        self::PAYOUT,
        self::REVERSAL,
        self::ADJUSTMENT,
    ];

    public static function assertValid(string $kind): void
    {
        if (! in_array($kind, self::ALL, true)) {
            throw new InvalidArgumentException(sprintf('Unknown ledger transaction kind "%s".', $kind));
        }
    }
}
