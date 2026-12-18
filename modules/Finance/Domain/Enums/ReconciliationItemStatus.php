<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Enums;

use Common\State\TransitionGuard;
use InvalidArgumentException;

/**
 * Payout reconciliation item state machine (FIN-006):
 *
 *   pending → matched | mismatched   (terminal both)
 *
 * @covers FIN-006
 */
enum ReconciliationItemStatus: string
{
    case Pending    = 'pending';
    case Matched    = 'matched';
    case Mismatched = 'mismatched';

    /** @var array<string, list<string>> TransitionGuard map (terminal = []). */
    public const MAP = [
        'pending'    => ['matched', 'mismatched'],
        'matched'    => [],
        'mismatched' => [],
    ];

    /** @return list<string> raw status values */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public static function assertValid(string $status): void
    {
        if (! in_array($status, self::values(), true)) {
            throw new InvalidArgumentException(sprintf('Unknown reconciliation status "%s".', $status));
        }
    }

    /** Guarded transition (throws InvalidTransitionException on violation). */
    public static function assertTransition(string $from, string $to, string $context = 'reconciliation_item'): void
    {
        TransitionGuard::assert($from, $to, self::MAP, $context);
    }

    public static function canTransition(string $from, string $to): bool
    {
        return TransitionGuard::canTransition($from, $to, self::MAP);
    }
}
