<?php

declare(strict_types=1);

namespace Common\Marketplace;

/**
 * The guard's typed refusal (the SSOT §7.5 stable error codes) — carries
 * the structured decision so the caller's error surface stays honest.
 */
final class CapabilityException extends \RuntimeException
{
    public const CAPABILITY_UNKNOWN              = 'CAPABILITY_UNKNOWN';
    public const CAPABILITY_DISABLED             = 'CAPABILITY_DISABLED';
    public const CAPABILITY_PREREQUISITE_MISSING = 'CAPABILITY_PREREQUISITE_MISSING';
    public const CONFIG_MISSING                  = 'CONFIG_MISSING';

    private function __construct(
        public readonly string $errorCode,
        public readonly CapabilityDecision $decision,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function unknownCapability(string $capabilityKey): self
    {
        return new self(
            self::CAPABILITY_UNKNOWN,
            new CapabilityDecision($capabilityKey, false, CapabilityDecision::UNKNOWN_CAPABILITY, OperatingMode::MULTI_VENDOR, 0),
            sprintf('[marketplace] capability "%s" is not registered; failing closed.', $capabilityKey),
        );
    }

    public static function disabled(CapabilityDecision $decision): self
    {
        $code = $decision->reason === CapabilityDecision::DISABLED_MISSING_PREREQUISITE
            ? self::CAPABILITY_PREREQUISITE_MISSING
            : self::CAPABILITY_DISABLED;

        return new self(
            $code,
            $decision,
            sprintf(
                '[marketplace] capability "%s" is unavailable (%s, mode %s, config v%d%s).',
                $decision->key,
                $decision->reason,
                $decision->operatingMode->value,
                $decision->configVersion,
                $decision->missingRequirements === [] ? '' : '; missing: ' . implode(', ', $decision->missingRequirements),
            ),
        );
    }

    public static function configMissing(string $marketplaceKey): self
    {
        return new self(
            self::CONFIG_MISSING,
            new CapabilityDecision($marketplaceKey, false, CapabilityDecision::DISABLED_BY_POLICY, OperatingMode::MULTI_VENDOR, 0),
            sprintf(
                '[marketplace] no active marketplace configuration exists for "%s"; failing closed '
                . '(run the MOM-02 migration / marketplace configuration publication first).',
                $marketplaceKey,
            ),
        );
    }
}
