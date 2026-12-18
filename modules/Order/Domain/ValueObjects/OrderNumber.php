<?php

declare(strict_types=1);

namespace Modules\Order\Domain\ValueObjects;

use Common\Identity\OpaqueId;
use InvalidArgumentException;

/**
 * Public order reference: "FM-" + 22-char base62 OpaqueId (25 chars total,
 * server-generated — never client input; PRD §10.7 order_number).
 *
 * Uniqueness is probabilistic (62^22 space) plus the UNIQUE index on the
 * orders table; the format is validated on every read so a malformed
 * reference never reaches the database as a lookup key.
 *
 * The canonical pattern lives here; Modules\Order\Config\OrderRules re-exports
 * it for config-level validation surfaces.
 *
 * @covers PAY-001
 */
final class OrderNumber
{
    public const PREFIX = 'FM-';

    /** @var string full validated reference, e.g. "FM-4fX9cZKa7vBq2T3wR1mN5a" */
    public readonly string $value;

    /**
     * Canonical format regex: FM- + exactly 22 base62 characters.
     *
     * @var non-empty-string
     */
    public const PATTERN = '/^FM-[0-9A-Za-z]{22}$/';

    private function __construct(string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Order number "%s" must match %s.', $value, self::PATTERN),
            );
        }

        $this->value = $value;
    }

    /** Server-side minting: FM- + fresh OpaqueId (secure randomness). */
    public static function generate(): self
    {
        return new self(self::PREFIX . OpaqueId::generate()->value);
    }

    /** Validate an inbound reference (URL path, provider callback). */
    public static function fromString(string $value): self
    {
        return new self($value);
    }

    /** Format gate without exception control flow. */
    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
