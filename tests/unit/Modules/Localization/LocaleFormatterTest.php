<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Localization;

use Common\Money\Money;
use Modules\Localization\Domain\Locale\LocaleFormatter;
use PHPUnit\Framework\TestCase;

/**
 * D06-BUILD-01 (DEC-023): per-locale money/date formatting through intl
 * — presentation only, persistence stays exact minor units (ADR-0024).
 *
 * ENV-GATED on intl presence (the static toolchain carries no intl; CI
 * carries the lane — the MySQL-lane posture for engine-side evidence).
 *
 * @covers DEC-023
 */
final class LocaleFormatterTest extends TestCase
{
    public function testMoneyRendersPerLocaleThroughIntl(): void
    {
        if (!class_exists(\NumberFormatter::class)) {
            $this->markTestSkipped('intl is absent from this static toolchain — the lane rides CI.');
        }

        $formatter = new LocaleFormatter();

        $idr = Money::fromDecimal('157505.00', 'IDR');

        $this->assertStringContainsString('Rp', $formatter->formatMoney($idr, 'id'));
        $this->assertStringContainsString('IDR', $formatter->formatMoney($idr, 'en'));

        $usd = Money::fromDecimal('9.99', 'USD');

        $this->assertStringContainsString('$', $formatter->formatMoney($usd, 'en'));
    }

    public function testAnUnsupportedLocaleFallsBackToEnDeterministically(): void
    {
        if (!class_exists(\NumberFormatter::class)) {
            $this->markTestSkipped('intl is absent from this static toolchain — the lane rides CI.');
        }

        $formatter = new LocaleFormatter();

        $usd = Money::fromDecimal('9.99', 'USD');

        $this->assertSame(
            $formatter->formatMoney($usd, 'fr'),
            $formatter->formatMoney($usd, 'en'),
        );
    }
}
