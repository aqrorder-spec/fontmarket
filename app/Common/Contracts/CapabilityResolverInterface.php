<?php

declare(strict_types=1);

namespace Common\Contracts;

use Common\Marketplace\CapabilityDecision;

/**
 * The marketplace capability resolver contract (the owner SSOT §7.1 — the
 * ADR-0011/0012 kernel pattern: the contract lives in the shared kernel,
 * the Settings module owns the implementation). Resolution precedence per
 * the SSOT §4.2: registry identity -> active configuration -> policy
 * validation (prerequisites); authorization is the caller's own layer and
 * is NEVER implied by capability availability.
 */
interface CapabilityResolverInterface
{
    /**
     * @param list<string> $capabilityKeys
     *
     * @return array<string, CapabilityDecision> keyed by capability key
     */
    public function decideMany(string $marketplaceKey, array $capabilityKeys): array;

    public function decide(string $marketplaceKey, string $capabilityKey): CapabilityDecision;
}
