<?php

declare(strict_types=1);

namespace Tests\Support\Creator;

use Modules\Creator\Application\Contracts\CredentialVerifierInterface;

/**
 * PM-RIDER-01 (PM-AUD-05 PM5-CRE-04c): fixed-answer credential verifier —
 * the payout re-authentication seam's fake for unit/feature lanes that
 * drive the command past (or into) the gate without hashing a real
 * password (the REAL verifier has its own lanes through Shield).
 */
final class FixedCredentialVerifier implements CredentialVerifierInterface
{
    public function __construct(private readonly bool $verifies)
    {
    }

    public function verify(int $userId, string $password): bool
    {
        return $this->verifies;
    }
}
