<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

final class ConfigVersionConflict extends \RuntimeException
{
    public static function expected(int $expected, int $actual): self
    {
        return new self(sprintf(
            '[marketplace] stale expected_config_version %d (active is v%d): no partial write happened — '
            . 're-read the active configuration and retry (optimistic concurrency, SSOT §6.3).',
            $expected,
            $actual,
        ));
    }
}
