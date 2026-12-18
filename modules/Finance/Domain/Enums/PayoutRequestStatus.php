<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Enums;

use Common\State\TransitionGuard;
use InvalidArgumentException;

/**
 * Payout request state machine (FIN-004/005; invariant 13):
 *
 *   requested → approved | rejected
 *   approved  → processed | failed
 *   processed / rejected / failed = terminal
 *
 * Stored as VARCHAR (schema stays CHECK-free) and validated through
 * Common\State\TransitionGuard — every status change runs through a domain
 * use case (ApprovePayout / ProcessPayout), never raw UPDATEs.
 *
 * @covers FIN-004 FIN-005
 */
enum PayoutRequestStatus: string
{
    case Requested = 'requested';
    case Approved  = 'approved';
    case Rejected  = 'rejected';
    case Processed = 'processed';
    case Failed    = 'failed';

    /** @var array<string, list<string>> TransitionGuard map (terminal = []). */
    public const MAP = [
        'requested' => ['approved', 'rejected'],
        'approved'  => ['processed', 'failed'],
        'processed' => [],
        'rejected'  => [],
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
            throw new InvalidArgumentException(sprintf('Unknown payout request status "%s".', $status));
        }
    }

    /** Guarded transition (throws InvalidTransitionException on violation). */
    public static function assertTransition(string $from, string $to, string $context = 'payout_request'): void
    {
        TransitionGuard::assert($from, $to, self::MAP, $context);
    }

    public static function canTransition(string $from, string $to): bool
    {
        return TransitionGuard::canTransition($from, $to, self::MAP);
    }
}
