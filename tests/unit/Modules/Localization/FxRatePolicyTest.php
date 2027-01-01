<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Localization;

use Modules\Localization\Domain\Exceptions\InvalidFxRate;
use Modules\Localization\Domain\FxRatePolicy;
use PHPUnit\Framework\TestCase;

/**
 * D06-BUILD-01 (DEC-022): the rate's exact scaled-integer precision —
 * pure string math, never a float, on both sides of the round trip.
 *
 * @covers LOC-001 DEC-022
 */
final class FxRatePolicyTest extends TestCase
{
    public function testRatesRoundTripExactlyThroughTheScaledInteger(): void
    {
        foreach (['15750.5', '1', '0.0001234567', '15750.1234567890', '99999999.9999999999', '15'] as $rate) {
            $scaled = FxRatePolicy::parseScaled($rate);

            // The VALUE round-trips exactly: re-parsing the formatted
            // string yields the identical scaled integer (trailing input
            // zeros are presentation — '15750.1234567890' canonically
            // formats as '15750.123456789', the same rate × 10^10).
            $this->assertSame($scaled, FxRatePolicy::parseScaled(FxRatePolicy::formatScaled($scaled)), $rate);
        }
    }

    public function testCanonicalFormsFormatWithoutInventedDigits(): void
    {
        $this->assertSame('15750.5', FxRatePolicy::formatScaled(FxRatePolicy::parseScaled('15750.5')));
        $this->assertSame('15', FxRatePolicy::formatScaled(FxRatePolicy::parseScaled('15')));
        $this->assertSame('0.0001234567', FxRatePolicy::formatScaled(FxRatePolicy::parseScaled('0.0001234567')));
    }

    public function testScaleOverflowIsRefusedNeverTruncated(): void
    {
        $this->expectException(InvalidFxRate::class);

        FxRatePolicy::parseScaled('1.12345678901'); // 11 fraction digits
    }

    public function testZeroNegativeAndMalformedRatesAreRefused(): void
    {
        foreach (['0', '0.0', '-1.5', 'abc', '', '1.2.3', '.5', '1,5'] as $rate) {
            try {
                FxRatePolicy::parseScaled($rate);
                $this->fail(sprintf('Rate %s should have been refused.', $rate));
            } catch (InvalidFxRate $refused) {
                $this->assertStringContainsString('invalid', $refused->getMessage());
            }
        }
    }

    public function testTheScaledIntegerIsTheRateTimesTenBillionExactly(): void
    {
        // 15750.5 × 10^10 = 157,505,000,000,000 — fits BIGINT exactly.
        $this->assertSame(157505000000000, FxRatePolicy::parseScaled('15750.5'));
        $this->assertSame(1, FxRatePolicy::parseScaled('0.0000000001'));
    }
}
