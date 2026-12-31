<?php

declare(strict_types=1);

namespace Common\Marketplace;

/**
 * The marketplace operating mode (the owner SSOT
 * docs/architecture/MARKETPLACE-OPERATING-MODE-ARCHITECTURE.md §3 / §7.2):
 * an immutable, code-defined registry value — database values must be
 * validated against it and arbitrary strings are forbidden.
 *
 * MOM-01 (2027-01-01).
 */
enum OperatingMode: string
{
    case SINGLE_VENDOR = 'SINGLE_VENDOR';
    case MULTI_VENDOR = 'MULTI_VENDOR';

    /**
     * The parsed mode for a persisted configuration row; anything but the
     * two registered values is a fail-closed integrity error, never a
     * silent default.
     */
    public static function fromStored(string $value): self
    {
        return self::tryFrom($value) ?? throw InvalidOperatingMode::forValue($value);
    }
}
