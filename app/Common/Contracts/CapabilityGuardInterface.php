<?php

declare(strict_types=1);

namespace Common\Contracts;

/**
 * The marketplace capability guard (the SSOT §7.1): a use-case-level
 * fail-closed assert — unknown keys and unavailable capabilities throw the
 * typed CapabilityException carrying the structured decision and the
 * stable error code. Hiding a menu is never enforcement; application use
 * cases and domain invariants reject invalid operations themselves.
 */
interface CapabilityGuardInterface
{
    public function assertEnabled(string $marketplaceKey, string $capabilityKey): void;
}
