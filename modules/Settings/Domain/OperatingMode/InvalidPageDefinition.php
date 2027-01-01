<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

final class InvalidPageDefinition extends \RuntimeException
{
    public static function blankField(string $key): self
    {
        return new self(sprintf(
            '[marketplace] page registry entry "%s" carries a blank key/label/href/permission — a broken page registry fails closed.',
            $key,
        ));
    }

    public static function duplicateKey(string $key): self
    {
        return new self(sprintf(
            '[marketplace] page registry declares the page key "%s" twice — a broken page registry fails closed.',
            $key,
        ));
    }

    public static function unknownCapability(string $key, string $capabilityKey): self
    {
        return new self(sprintf(
            '[marketplace] page registry entry "%s" requires unregistered capability "%s" — pages may never define capabilities (SSOT §4.1 discipline).',
            $key,
            $capabilityKey,
        ));
    }
}
