<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

/**
 * One approved capability override (MOM-02/§4.2): an override may only
 * turn a registered capability OFF or back ON WITHIN its allowed modes —
 * never on against the mode, never for an unregistered key (validated at
 * the application boundary by the publisher).
 *
 * @covers MOM-02
 */
final class CapabilityOverride
{
    public function __construct(
        public readonly string $capabilityKey,
        public readonly bool $enabled,
        public readonly string $reason,
        public readonly int $configVersion,
    ) {
    }

    /**
     * @param array<string, mixed> $row marketplace_capability_overrides row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['capability_key'],
            (bool) $row['enabled'],
            (string) $row['reason'],
            (int) $row['config_version'],
        );
    }
}
