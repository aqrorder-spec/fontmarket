<?php

declare(strict_types=1);

namespace Tests\Unit\Common;

use Common\Money\Money;
use InvalidArgumentException;
use Tests\Support\TestCase;

/**
 * Money value object rules (PRD §6.9: integer minor units, no floats;
 * invariants 3/11 snapshot integrity).
 *
 * @covers PRD FIN-001 CHK-002 PAY-001
 */
final class MoneyTest extends TestCase
{
    public function testFromMinorAndBack(): void
    {
        $money = Money::fromMinor(125000, 'IDR');

        $this->assertSame(125000, $money->minor);
        $this->assertSame('IDR', $money->currency);
        $this->assertSame('1250.00', $money->toDecimalString());
        $this->assertSame(['amount_minor' => 125000, 'currency' => 'IDR'], $money->toArray());
    }

    public function testDecimalParsingIsLocaleIndependent(): void
    {
        $this->assertSame(125000, Money::fromDecimal('1250.00', 'IDR')->minor);
        $this->assertSame(1, Money::fromDecimal('0.01', 'USD')->minor);
    }

    /**
     * Precision policy (owner decision 2026-12-22, session 15): more
     * than 2 fraction digits is REJECTED — the old regex admitted 1-4
     * digits while scaling by 100, silently corrupting "125.123" into
     * minor 12623. This input lane feeds user-supplied pricing and
     * payout amounts, so the corruption was exploitable.
     */
    public function testDecimalInputBeyondTwoFractionDigitsIsRejectedNotCorrupted(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromDecimal('125.123', 'USD');
    }

    public function testFourFractionDigitsAreRejectedToo(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromDecimal('0.0001', 'IDR');
    }

    public function testOneAndTwoFractionDigitsRoundTrip(): void
    {
        $this->assertSame(12500, Money::fromDecimal('125', 'USD')->minor);
        $this->assertSame(12512, Money::fromDecimal('125.12', 'USD')->minor);
        $this->assertSame(12500, Money::fromDecimal('125.0', 'USD')->minor);
    }

    public function testCurrencyMismatchIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::fromMinor(1, 'USD')->add(Money::fromMinor(1, 'IDR'));
    }

    public function testNegativeMoneyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::fromMinor(-1, 'IDR');
    }

    public function testPercentBpsComputesCommissionSnapshot(): void
    {
        $gross = Money::fromMinor(100000, 'IDR');

        // 15.00% commission (value chosen by test only - business rate is TBD/DEC-010)
        $fee = $gross->percentBps(1500);

        $this->assertSame(15000, $fee->minor);
        $this->assertSame('150.00', $fee->toDecimalString());
    }

    public function testSubtractionCannotGoNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::fromMinor(50, 'IDR')->subtract(Money::fromMinor(51, 'IDR'));
    }
}
