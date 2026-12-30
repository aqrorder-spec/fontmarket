<?php

declare(strict_types=1);

namespace Modules\Creator\Application\Contracts;

/**
 * PM-RIDER-01 (PM-AUD-05 PM5-CRE-04c, 2026-12-30): credential
 * re-verification seam for payout-profile changes (PRD :1104).
 *
 * The port lives in the CONSUMING module (the OrderRecipientQueryInterface
 * pattern); the adapter delegates to the Identity module's Shield seam.
 * The mechanism resolved by this batch is the only credential the platform
 * implements today — the password (Shield `auth_identities`,
 * `email_password`); the MFA alternative stays owner-side OPEN
 * (AUTH-006/IDN-03) and this seam keeps it swappable when that decision
 * lands (a future MFA-aware adapter replaces the implementation, the
 * command's gate never changes).
 *
 * @covers CRT-005
 */
interface CredentialVerifierInterface
{
    /**
     * True when the presented password verifies against the user's stored
     * credential; false for a wrong password OR an unknown user (no
     * existence oracle at the gate).
     */
    public function verify(int $userId, string $password): bool;
}
