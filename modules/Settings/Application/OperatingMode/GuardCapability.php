<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Contracts\CapabilityGuardInterface;
use Common\Marketplace\CapabilityException;
use Common\Contracts\CapabilityResolverInterface;

/**
 * The guard (MOM-03, SSOT §7.5): the enforcement seam use cases call
 * BEFORE their state mutation. Refusals are the typed CapabilityException
 * carrying the structured decision (stable error codes); unknown keys
 * and missing configurations fail closed — never a silent pass.
 *
 * @covers MOM-03
 */
final class GuardCapability implements CapabilityGuardInterface
{
    public function __construct(
        private readonly CapabilityResolverInterface $resolver,
    ) {
    }

    public function assertEnabled(string $marketplaceKey, string $capabilityKey): void
    {
        $decision = $this->resolver->decide($marketplaceKey, $capabilityKey);

        if (! $decision->isKnown()) {
            throw CapabilityException::unknownCapability($capabilityKey);
        }

        if (! $decision->enabled) {
            throw CapabilityException::disabled($decision);
        }
    }
}
