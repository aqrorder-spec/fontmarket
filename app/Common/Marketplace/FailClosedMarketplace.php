<?php

declare(strict_types=1);

namespace Common\Marketplace;

use Common\Contracts\CapabilityGuardInterface;
use Common\Contracts\CapabilityResolverInterface;
use Common\Contracts\OperatingModeProviderInterface;

/**
 * The pruned-deployment fallback for the marketplace operating-mode
 * services (the outbox/audit fallback pattern): when the Settings module
 * tree is absent there is NO active configuration, and the operating-mode
 * plane FAILS CLOSED — every resolution, guard assertion and mode read
 * throws the typed configMissing refusal. It never silently passes a
 * capability gate (that would turn a pruned deployment into an
 * ungated marketplace).
 */
final class FailClosedMarketplace implements
    CapabilityResolverInterface,
    CapabilityGuardInterface,
    OperatingModeProviderInterface
{
    public function decideMany(string $marketplaceKey, array $capabilityKeys): array
    {
        throw CapabilityException::configMissing($marketplaceKey);
    }

    public function decide(string $marketplaceKey, string $capabilityKey): CapabilityDecision
    {
        throw CapabilityException::configMissing($marketplaceKey);
    }

    public function assertEnabled(string $marketplaceKey, string $capabilityKey): void
    {
        throw CapabilityException::configMissing($marketplaceKey);
    }

    public function current(string $marketplaceKey): OperatingMode
    {
        throw CapabilityException::configMissing($marketplaceKey);
    }

    public function currentVersion(string $marketplaceKey): int
    {
        throw CapabilityException::configMissing($marketplaceKey);
    }
}
