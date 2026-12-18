<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Exceptions;

use InvalidArgumentException;

/**
 * A settings value failed its SettingsCatalog validation rules (PRD §13.2:
 * typed + validated settings). Carries the per-key reason so the admin
 * surface can flash exactly which row was rejected.
 */
final class InvalidSettingValue extends InvalidArgumentException
{
    public static function forKey(string $key, string $reason): self
    {
        return new self(sprintf('Invalid value for setting "%s": %s.', $key, $reason));
    }
}
