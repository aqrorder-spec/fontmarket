<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

/**
 * A configuration DRAFT awaiting publication (MOM-03): the target mode is
 * pinned to the ACTIVE mode — mode CHANGES go through the transition
 * state machine (MOM-05/06 batches), never a direct publication — and
 * the overrides are the COMPLETE set for the next version.
 *
 * @covers MOM-03
 */
final class MarketplaceConfigurationDraft
{
    /**
     * @param array<string, array{enabled: bool, reason: string}> $overrides by capability key
     */
    public function __construct(
        public readonly string $operatingMode,
        public readonly array $overrides,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $mode = (string) ($payload['operating_mode'] ?? '');
        $overrides = [];

        foreach ((array) ($payload['overrides'] ?? []) as $key => $override) {
            $overrides[(string) $key] = [
                'enabled' => (bool) ($override['enabled'] ?? false),
                'reason'  => (string) ($override['reason'] ?? ''),
            ];
        }

        return new self($mode, $overrides);
    }
}
