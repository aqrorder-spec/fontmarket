<?php

declare(strict_types=1);

namespace Common\Money;

use InvalidArgumentException;
use JsonSerializable;

/**
 * Money value object: integer minor units + ISO-4217 currency
 * (PRD §6.9: floats are forbidden for money; invariant 3/11 for snapshots).
 */
final class Money implements JsonSerializable
{
    private function __construct(
        public readonly int $minor,
        public readonly string $currency,
    ) {
        if ($minor < 0) {
            throw new InvalidArgumentException('Money minor units must be non-negative.');
        }
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ISO-4217 currency "%s".', $currency));
        }
    }

    public static function fromMinor(int $minor, string $currency): self
    {
        return new self($minor, $currency);
    }

    /**
     * Parse from a decimal string like "12500.00" (locale-independent).
     *
     * Precision policy (owner decision 2026-12-22, session 15): exactly
     * 0-2 fraction digits are representable in minor units; MORE than 2
     * fraction digits is REJECTED, never silently truncated or corrupted
     * (the old regex admitted 1-4 digits while scaling by only 100 —
     * "125.123" would have persisted as minor 12623).
     */
    public static function fromDecimal(string $decimal, string $currency): self
    {
        if (preg_match('/^\d+(\.\d{1,2})?$/', $decimal) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid decimal amount "%s".', $decimal));
        }

        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '0');

        $minor = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        return new self($minor, $currency);
    }

    public static function zero(string $currency): self
    {
        return new self(0, $currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        if ($other->minor > $this->minor) {
            throw new InvalidArgumentException('Money subtraction would go negative.');
        }

        return new self($this->minor - $other->minor, $this->currency);
    }

    /** Ratio in basis points, e.g. 1500 = 15.00% (commission snapshot, FIN-001). */
    public function percentBps(int $basisPoints): self
    {
        if ($basisPoints < 0 || $basisPoints > 10000) {
            throw new InvalidArgumentException('Basis points must be within 0..10000.');
        }

        return new self(intdiv($this->minor * $basisPoints, 10000), $this->currency);
    }

    public function equals(self $other): bool
    {
        return $this->minor === $other->minor && $this->currency === $other->currency;
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function toDecimalString(): string
    {
        return sprintf('%d.%02d', intdiv($this->minor, 100), $this->minor % 100);
    }

    public function toArray(): array
    {
        return ['amount_minor' => $this->minor, 'currency' => $this->currency];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __toString(): string
    {
        return $this->toDecimalString() . ' ' . $this->currency;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException(
                sprintf('Currency mismatch: %s vs %s.', $this->currency, $other->currency)
            );
        }
    }
}
