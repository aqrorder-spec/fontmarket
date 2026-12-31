<?php

declare(strict_types=1);

namespace Common\Marketplace;

/**
 * A persisted operating-mode value that is not one of the two registered
 * modes (the SSOT §3: database values are validated against the registry;
 * arbitrary strings are forbidden — fail closed).
 */
final class InvalidOperatingMode extends \RuntimeException
{
    public static function forValue(string $value): self
    {
        return new self(sprintf(
            '[marketplace] "%s" is not a registered operating mode (SINGLE_VENDOR | MULTI_VENDOR); refusing to resolve.',
            $value,
        ));
    }
}
