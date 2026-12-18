<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Exceptions;

use OutOfBoundsException;

/**
 * Requested settings key is not in the SettingsCatalog (typo guard — the
 * catalog is the single closed registry of PRD §13.2 rows).
 */
final class SettingKeyNotFound extends OutOfBoundsException
{
    public static function forKey(string $key): self
    {
        return new self(sprintf('Setting key "%s" is not defined in the Settings catalog.', $key));
    }
}
