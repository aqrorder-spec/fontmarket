<?php

declare(strict_types=1);

namespace Modules\Identity\Domain;

/**
 * MFA policy seam — AUTH-006 (PRD: "Sistem mendukung MFA untuk akun
 * privileged", SHOULD priority).
 *
 * @covers AUTH-006
 *
 * Shield 1.2 has NO built-in MFA mechanism, and this branch deliberately
 * invents none: the policy ONLY answers "does this Shield group require
 * MFA?" from a config-driven required-groups list (default EMPTY — the PRD
 * marks MFA as SHOULD, so nothing is enforced until a mechanism is chosen).
 *
 * Enforcement point (documented, NOT implemented — @todo NEEDS_REVIEW):
 * the login flow must consult `MfaPolicy::requiresFor(<actor group>)`
 * immediately AFTER successful credential verification and BEFORE the
 * authenticated session is promoted (i.e. in
 * Modules\Identity\Infrastructure\ShieldUserRepository::attemptLogin, right
 * before returning success, using the authenticating user's groups). Until
 * the mechanism is decided (DEC register), the policy returns false for
 * every group by default.
 *
 * Domain-pure: the group list is injected; Config-layer resolution happens
 * in Modules\Identity\Config\Services::mfaPolicy().
 */
final class MfaPolicy
{
    /**
     * @param list<string> $requiredGroups Shield groups for which MFA is required (config-driven; default empty).
     */
    private function __construct(private readonly array $requiredGroups)
    {
    }

    /**
     * @param list<string> $requiredGroups
     */
    public static function fromGroups(array $requiredGroups): self
    {
        return new self(array_values(array_unique(array_map('strtolower', $requiredGroups))));
    }

    /** Policy with an empty required list (PRD SHOULD → nothing enforced by default). */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Does the given Shield group require MFA before privileged access?
     */
    public function requiresFor(string $group): bool
    {
        return in_array(strtolower($group), $this->requiredGroups, true);
    }

    /**
     * @return list<string>
     */
    public function requiredGroups(): array
    {
        return $this->requiredGroups;
    }
}
