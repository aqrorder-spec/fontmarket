<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

use Common\Marketplace\OperatingMode;

final class InvalidConfigurationDraft extends \RuntimeException
{
    public static function overrideAgainstMode(string $capabilityKey, OperatingMode $mode): self
    {
        return new self(sprintf(
            '[marketplace] override for "%s" enables it against mode %s — an override may only turn a capability '
            . 'OFF or back on WITHIN its allowed modes (SSOT §4.2), never on against the mode.',
            $capabilityKey,
            $mode->value,
        ));
    }

    public static function modeChangeRequiresTransition(OperatingMode $from, OperatingMode $to): self
    {
        return new self(sprintf(
            '[marketplace] publication cannot change the operating mode (%s -> %s): mode changes go through the '
            . 'transition state machine (marketplace_mode_transitions; MOM-05/06 batches), never a direct update.',
            $from->value,
            $to->value,
        ));
    }

    public static function reasonTooLong(string $capabilityKey, int $limit): self
    {
        return new self(sprintf(
            '[marketplace] override reason for "%s" exceeds the %d-character column limit.',
            $capabilityKey,
            $limit,
        ));
    }

    public static function blankReason(string $capabilityKey): self
    {
        return new self(sprintf(
            '[marketplace] override for "%s" requires a non-empty approved reason.',
            $capabilityKey,
        ));
    }
}
