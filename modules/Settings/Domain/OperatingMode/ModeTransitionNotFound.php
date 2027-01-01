<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

final class ModeTransitionNotFound extends \RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('[marketplace] mode transition %d does not exist.', $id));
    }
}
