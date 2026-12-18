<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Enums;

use Common\State\TransitionGuard;
use InvalidArgumentException;

/**
 * Payout provider transfer state machine (FIN-005/006):
 *
 *   sent → confirmed | failed   (terminal both)
 *
 * The provider transfer itself is out of scope for the MVP (DEC-006/011:
 * fake provider TBD), so 'sent' rows are what ReconcilePayouts picks up.
 *
 * @covers FIN-005 FIN-006
 */
enum PayoutTransactionStatus: string
{
    case Sent      = 'sent';
    case Confirmed = 'confirmed';
    case Failed    = 'failed';

    /** @var array<string, list<string>> TransitionGuard map (terminal = []). */
    public const MAP = [
        'sent'      => ['confirmed', 'failed'],
        'confirmed' => [],
        'failed'    => [],
    ];

    /** @return list<string> raw status values */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public static function assertValid(string $status): void
    {
        if (! in_array($status, self::values(), true)) {
            throw new InvalidArgumentException(sprintf('Unknown payout transaction status "%s".', $status));
        }
    }

    /** Guarded transition (throws InvalidTransitionException on violation). */
    public static function assertTransition(string $from, string $to, string $context = 'payout_transaction'): void
    {
        TransitionGuard::assert($from, $to, self::MAP, $context);
    }

    public static function canTransition(string $from, string $to): bool
    {
        return TransitionGuard::canTransition($from, $to, self::MAP);
    }
}
