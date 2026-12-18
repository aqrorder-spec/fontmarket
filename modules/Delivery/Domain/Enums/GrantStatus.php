<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Enums;

use Common\State\TransitionGuard;

/**
 * Download-grant lifecycle states (STR-008; PRD §6.8 download lifecycle
 * steps 5-6: issue temporary access -> record result).
 *
 *   issued  — the live short-TTL grant (presigned URL or proxied stream).
 *   redeemed— the buyer consumed the grant (terminal).
 *   expired — TTL elapsed (terminal; swept by delivery:expire-grants or
 *             lazily at redemption time).
 *   revoked — admin/business forced invalidation (terminal).
 *
 * Transitions run through Common\State\TransitionGuard against MAP (PRD
 * §6.3 note: every transition runs through a domain use case); `issued`
 * is the only live state, the other three are terminal.
 *
 * @covers STR-008
 */
enum GrantStatus: string
{
    case ISSUED = 'issued';
    case REDEEMED = 'redeemed';
    case EXPIRED = 'expired';
    case REVOKED = 'revoked';

    /**
     * Allowed transition map (TransitionGuard::assert input shape):
     * issued => [redeemed, expired, revoked]; the terminal states map to
     * empty lists so any further transition is rejected.
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'issued'  => ['redeemed', 'expired', 'revoked'],
        'redeemed' => [],
        'expired' => [],
        'revoked' => [],
    ];

    /**
     * Backing values of all cases (TransitionGuard::assertValidCase input).
     *
     * @return list<string>
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Guard-driven possibility check for this status' transition into $to
     * (never a substitute for TransitionGuard::assert inside a use case).
     */
    public function canBecome(self $to): bool
    {
        return TransitionGuard::canTransition($this->value, $to->value, self::MAP);
    }
}
