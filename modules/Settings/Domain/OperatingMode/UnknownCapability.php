<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

final class UnknownCapability extends \RuntimeException
{
    public static function forKey(string $key): self
    {
        return new self(sprintf(
            '[marketplace] capability key "%s" is not registered; the registry is code-defined (SSOT §4.1) — database records may never define capabilities.',
            $key,
        ));
    }
}
