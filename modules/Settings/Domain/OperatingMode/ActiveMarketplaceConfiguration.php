<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

use Common\Marketplace\OperatingMode;

/**
 * The ACTIVE marketplace configuration read model (MOM-02): the settings
 * row (mode + active version pointer) plus the current approved
 * overrides for that scope. This is the resolver/guard's whole world —
 * the registry stays in code.
 *
 * @covers MOM-02
 */
final class ActiveMarketplaceConfiguration
{
    /**
     * @param array<string, CapabilityOverride> $overrides by capability key
     */
    public function __construct(
        public readonly int $id,
        public readonly string $marketplaceKey,
        public readonly string $scopeType,
        public readonly string $scopeKey,
        public readonly OperatingMode $operatingMode,
        public readonly int $activeConfigVersion,
        public readonly string $status,
        public readonly array $overrides,
    ) {
    }

    public function overrideFor(string $capabilityKey): ?CapabilityOverride
    {
        return $this->overrides[$capabilityKey] ?? null;
    }

    /**
     * @param array<string, mixed>        $row       marketplace_settings row
     * @param list<array<string, mixed>>  $overrides marketplace_capability_overrides rows
     */
    public static function fromRows(array $row, array $overrides): self
    {
        $mapped = [];

        foreach ($overrides as $overrideRow) {
            $override = CapabilityOverride::fromRow($overrideRow);
            $mapped[$override->capabilityKey] = $override;
        }

        return new self(
            (int) $row['id'],
            (string) $row['marketplace_key'],
            (string) $row['scope_type'],
            (string) $row['scope_key'],
            OperatingMode::fromStored((string) $row['operating_mode']),
            (int) $row['active_config_version'],
            (string) $row['status'],
            $mapped,
        );
    }
}
