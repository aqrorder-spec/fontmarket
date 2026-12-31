<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

use Common\Marketplace\OperatingMode;

/**
 * One code-defined capability registry entry (the SSOT §4.1): the registry
 * lives in version-controlled code — database records may store approved
 * overrides but can never define new capabilities or change identity.
 *
 * @covers MOM-01
 */
final class MarketplaceCapability
{
    /**
     * @param list<OperatingMode> $allowedModes
     * @param array<string, bool> $defaultByMode
     * @param list<string> $requires
     * @param list<string> $permissions
     */
    private function __construct(
        public readonly string $key,
        public readonly string $domain,
        public readonly array $allowedModes,
        public readonly array $defaultByMode,
        public readonly array $requires,
        public readonly string $risk,
        public readonly string $disableStrategy,
        public readonly array $permissions,
    ) {
    }

    /**
     * @param array{
     *     domain: string,
     *     allowed_modes: list<string>,
     *     default_by_mode: array<string, bool>,
     *     requires?: list<string>,
     *     risk: string,
     *     disable_strategy: string,
     *     permissions?: list<string>,
     * } $definition
     */
    public static function fromDefinition(string $key, array $definition): self
    {
        $modes = array_map(
            static fn (string $mode): OperatingMode => OperatingMode::fromStored($mode),
            $definition['allowed_modes'],
        );

        $defaults = [];
        foreach ($definition['default_by_mode'] as $mode => $enabled) {
            $defaults[OperatingMode::fromStored((string) $mode)->value] = (bool) $enabled;
        }

        return new self(
            $key,
            (string) $definition['domain'],
            $modes,
            $defaults,
            array_map('strval', $definition['requires'] ?? []),
            (string) $definition['risk'],
            (string) $definition['disable_strategy'],
            array_map('strval', $definition['permissions'] ?? []),
        );
    }

    public function allowsMode(OperatingMode $mode): bool
    {
        return in_array($mode, $this->allowedModes, true);
    }

    public function defaultFor(OperatingMode $mode): bool
    {
        return $this->defaultByMode[$mode->value] ?? false;
    }

    /**
     * The registry invariant (the SSOT §4.1): the default table covers
     * every allowed mode — an allowed mode without a default is a broken
     * registry entry.
     */
    public function defaultsCoverAllowedModes(): bool
    {
        foreach ($this->allowedModes as $mode) {
            if (! array_key_exists($mode->value, $this->defaultByMode)) {
                return false;
            }
        }

        return true;
    }
}
