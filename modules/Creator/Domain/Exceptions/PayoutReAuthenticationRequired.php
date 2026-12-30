<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Exceptions;

use RuntimeException;

/**
 * PM-RIDER-01 (PM-AUD-05 PM5-CRE-04c, 2026-12-30): the payout-profile
 * save requires RE-AUTHENTICATION (PRD :1104) and the presented
 * credential did not verify. The mechanism is the only credential the
 * platform implements today — the password (Shield `auth_identities`,
 * `email_password`); the MFA alternative stays owner-side OPEN
 * (AUTH-006/IDN-03) and the `CredentialVerifierInterface` seam keeps it
 * swappable when that decision lands.
 *
 * 403 semantics: the actor is authenticated but must re-confirm the
 * credential before touching payout data.
 *
 * @covers CRT-005
 */
final class PayoutReAuthenticationRequired extends RuntimeException
{
    public static function forUser(int $userId): self
    {
        return new self(sprintf(
            'Re-authentication is required before changing payout details (user #%d). Please confirm your current password and try again.',
            $userId,
        ));
    }
}
