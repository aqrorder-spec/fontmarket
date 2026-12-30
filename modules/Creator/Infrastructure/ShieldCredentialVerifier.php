<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure;

use Modules\Creator\Application\Contracts\CredentialVerifierInterface;

/**
 * PM-RIDER-01 (PM-AUD-05 PM5-CRE-04c, 2026-12-30): the payout
 * re-authentication gate's adapter — delegates to the Identity module's
 * Shield seam (the OrderRecipientProvider guarded-provider pattern: PHP
 * coupling is exactly this file, the command consumes the port only).
 *
 * The mechanism is the password credential because it is the only one
 * the platform implements (Shield `auth_identities`); the MFA
 * alternative stays owner-side OPEN (AUTH-006/IDN-03) — when that
 * decision lands, a new adapter replaces this one and the command's
 * gate never changes.
 *
 * @covers CRT-005
 */
final class ShieldCredentialVerifier implements CredentialVerifierInterface
{
    public function verify(int $userId, string $password): bool
    {
        return \Modules\Identity\Config\Services::shieldUserRepository()->verifyPassword($userId, $password);
    }
}
