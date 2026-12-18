<?php

declare(strict_types=1);

namespace Modules\License\Domain\Enums;

/**
 * Entitlement status machine (LIC-005; REA-MAP §4.7).
 *
 * Machine (PRD §6.7 entitlement semantics kept deliberately small):
 *   active -> revoked   (manual/policy revocation)
 *   revoked -> active   (manual re-instatement)
 *
 * Refund/dispute-driven revocation policy is DEC-012 (OPEN): the transitions
 * exist and run ONLY through a parameterized command
 * (Modules\License\Application\Commands\ChangeEntitlementStatus) — never an
 * automatic hook — until Product + Legal ratify the policy. Every applied
 * transition is recorded (audit + license.entitlement_status_changed event);
 * history rows are never deleted (LIC-005).
 *
 * The allowed-map is carried here (MAP) and enforced through
 * Common\State\TransitionGuard; drift between map keys and enum cases is
 * locked by Tests\Unit\Modules\License\EntitlementStatusTest.
 *
 * @covers LIC-005
 */
enum EntitlementStatus: string
{
    /** Entitlement covers downloads (default at issuance — LIC-003). */
    case ACTIVE = 'active';

    /** Revoked: does not authorize downloads; re-instatement is a recorded decision. */
    case REVOKED = 'revoked';

    /**
     * Allowed-map consumed by TransitionGuard (from-status => [to-status]).
     *
     * Keys and values are plain status strings because TransitionGuard works
     * on string keys; drift against the enum cases is locked by unit test.
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'active'  => ['revoked'],
        'revoked' => ['active'],
    ];

    /** @return list<string> all case values (TransitionGuard::assertValidCase input) */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /** Authorization gate for the download lifecycle (STR-008 seam input). */
    public function authorizesDownloads(): bool
    {
        return $this === self::ACTIVE;
    }
}
