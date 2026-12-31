<?php

declare(strict_types=1);

namespace Common\Marketplace;

/**
 * The structured capability decision (the SSOT §4.3): never a bare boolean —
 * the reason, the operating mode, the config version and the missing
 * prerequisites travel with the verdict so guards, logs and dashboards can
 * answer WHY.
 */
final class CapabilityDecision
{
    public const ENABLED_BY_MODE_DEFAULT        = 'ENABLED_BY_MODE_DEFAULT';
    public const ENABLED_BY_APPROVED_OVERRIDE   = 'ENABLED_BY_APPROVED_OVERRIDE';
    public const DISABLED_BY_OPERATING_MODE     = 'DISABLED_BY_OPERATING_MODE';
    public const DISABLED_BY_CONFIGURATION      = 'DISABLED_BY_CONFIGURATION';
    public const DISABLED_MISSING_PREREQUISITE  = 'DISABLED_MISSING_PREREQUISITE';
    public const DISABLED_BY_POLICY             = 'DISABLED_BY_POLICY';
    public const UNKNOWN_CAPABILITY             = 'UNKNOWN_CAPABILITY';

    /**
     * @param list<string> $missingRequirements
     */
    public function __construct(
        public readonly string $key,
        public readonly bool $enabled,
        public readonly string $reason,
        public readonly OperatingMode $operatingMode,
        public readonly int $configVersion,
        public readonly array $missingRequirements = [],
    ) {
    }

    public function isKnown(): bool
    {
        return $this->reason !== self::UNKNOWN_CAPABILITY;
    }
}
