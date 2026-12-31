<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

use Common\Marketplace\OperatingMode;

final class InvalidCapabilityDefinition extends \RuntimeException
{
    public static function unknownRequirement(string $key, string $required): self
    {
        return new self(sprintf(
            '[marketplace] registry entry "%s" requires unregistered capability "%s" — a broken dependency graph fails closed.',
            $key,
            $required,
        ));
    }

    public static function modeForbiddenRequirement(string $key, string $required, OperatingMode $mode): self
    {
        return new self(sprintf(
            '[marketplace] registry entry "%s" (allowed in %s) requires "%s" which is not allowed in that mode.',
            $key,
            $mode->value,
            $required,
        ));
    }

    public static function incompleteDefaults(string $key): self
    {
        return new self(sprintf(
            '[marketplace] registry entry "%s" lacks a default for one of its allowed modes.',
            $key,
        ));
    }

    /** @param list<string> $cycle */
    public static function circularDependency(array $cycle): self
    {
        return new self(sprintf(
            '[marketplace] capability dependency graph is circular: %s.',
            implode(' -> ', $cycle),
        ));
    }
}
