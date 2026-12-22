<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Money;

use Common\Money\SupportedCurrencies;
use InvalidArgumentException;
use Tests\Support\TestCase;

/**
 * Marketplace supported-currency allowlist (owner decision 2026-12-22:
 * IDR + USD only; session 15). This is the single closed set enforced
 * server-side across Catalog pricing, Cart→Checkout, Order placement,
 * Payment initiation, Finance payables/payouts, and Settings.
 *
 * Scope (per the decision): this is the MARKETPLACE set, not a payment
 * provider capability set — PayPal's own REST-API currency list is
 * checked by the PayPal adapter and does NOT include IDR (2026-12-22,
 * developer.paypal.com/api/codes/currency); that mismatch is recorded
 * as an owner decision in docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers PRD §6.9 (owner decision "Supported currencies: IDR, USD")
 */
final class SupportedCurrenciesTest extends TestCase
{
    public function testTheClosedSetIsExactlyIdrAndUsd(): void
    {
        $this->assertSame(['IDR', 'USD'], SupportedCurrencies::ALL);
        $this->assertSame(['IDR', 'USD'], SupportedCurrencies::caseValues());
    }

    public function testIdrAndUsdAreSupported(): void
    {
        $this->assertTrue(SupportedCurrencies::isSupported('IDR'));
        $this->assertTrue(SupportedCurrencies::isSupported('USD'));
        $this->assertTrue(SupportedCurrencies::isSupported('idr'));
        $this->assertTrue(SupportedCurrencies::isSupported(' usd '));
    }

    /**
     * @dataProvider unsupportedCurrencies
     */
    public function testEverythingElseIsUnsupportedAndFailsLoud(string $currency): void
    {
        $this->assertFalse(SupportedCurrencies::isSupported($currency));

        $this->expectException(InvalidArgumentException::class);

        SupportedCurrencies::assertSupported($currency);
    }

    /** @return list<list<string>> */
    public static function unsupportedCurrencies(): array
    {
        return [
            ['EUR'],
            ['GBP'],
            ['JPY'],
            ['SGD'],
            [''],
            ['XXX'],
        ];
    }

    public function testAssertSupportedNormalizesCase(): void
    {
        $this->assertSame('IDR', SupportedCurrencies::assertSupported('idr'));
        $this->assertSame('USD', SupportedCurrencies::assertSupported(' USD '));
    }

    public function testInListRuleMirrorsTheClosedSet(): void
    {
        $this->assertSame('in_list[IDR,USD]', SupportedCurrencies::inListRule());
    }
}
