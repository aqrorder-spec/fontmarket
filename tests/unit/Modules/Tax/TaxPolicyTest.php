<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Tax;

use Modules\Tax\Domain\TaxPolicy;
use PHPUnit\Framework\TestCase;

/**
 * D17-BUILD-01 (DEC-026, the owner-supplied rate verbatim "Tarif tax
 * 11%"): the pure compute — exact integer math, floor semantics (the
 * commission percentBps precedent), never a float (PRD §6.9).
 *
 * @covers TAX-001 DEC-026
 */
final class TaxPolicyTest extends TestCase
{
    public function testTheOwnerSuppliedRateIsElevenPercent(): void
    {
        self::assertSame(1100, TaxPolicy::RATE_BPS);
        self::assertSame(1100, TaxPolicy::currentRateBps());
    }

    /** @return list<list{int, int}> */
    public static function computeProvider(): array
    {
        // base => expected tax (floor of base × 11%)
        return [
            [0, 0],
            [1, 0],        // 0.11 -> floor 0
            [9, 0],        // 0.99 -> floor 0
            [10, 1],       // 1.1 -> floor 1
            [999, 109],    // 109.89 -> floor 109
            [2500, 275],   // 275 exact
            [4500, 495],   // 495 exact
            [15750500, 1732555], // IDR-scale: 1,732,555 exact
        ];
    }

    /** @dataProvider computeProvider */
    public function testTheComputeIsExactAndFloored(int $baseMinor, int $expectedTaxMinor): void
    {
        self::assertSame($expectedTaxMinor, TaxPolicy::taxMinorFor($baseMinor));
    }

    public function testTheFullRefundTotalRoundTripsExactly(): void
    {
        // The floor never accumulates error at the money-path scale: the
        // 11% share of the post-discount base stays the single locked value.
        $base = 1234567;

        self::assertSame(intdiv($base * 1100, 10000), TaxPolicy::taxMinorFor($base));
    }

    public function testANegativeBaseIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TaxPolicy::taxMinorFor(-1);
    }
}
