<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Catalog;

use Common\Money\Money;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Tests\Support\TestCase;

/**
 * Money price validation on the product entity (CAT-006; ADR-0010:
 * integer minor units + ISO currency, never float math):
 *   - price pair must be both-set or both-unset;
 *   - minor units non-negative;
 *   - currency is ISO-4217 shape;
 *   - Money::fromDecimal/minor round-trips what the form posts.
 *
 * @covers CAT-006
 */
final class ProductPriceValidationTest extends TestCase
{
    private const CREATOR = 7;

    public function testDraftStartsWithoutPrice(): void
    {
        $product = self::draft();

        self::assertNull($product->priceMinor);
        self::assertNull($product->currency);
    }

    public function testPricePairMustBeSetTogether(): void
    {
        // Entity-level invariant: half-set price is rejected.
        $this->expectException(\InvalidArgumentException::class);
        self::fromRow(['price_amount_minor' => 1900, 'currency' => null]);
    }

    public function testCurrencyOnlyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::fromRow(['price_amount_minor' => null, 'currency' => 'USD']);
    }

    public function testNegativeMinorUnitsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::fromRow(['price_amount_minor' => -1, 'currency' => 'USD']);
    }

    public function testLowercaseCurrencyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::fromRow(['price_amount_minor' => 1900, 'currency' => 'usd']);
    }

    public function testValidPriceRoundTrips(): void
    {
        $product = self::fromRow(['price_amount_minor' => 1900, 'currency' => 'USD']);

        self::assertSame(1900, $product->priceMinor);
        self::assertSame('USD', $product->currency);

        $repriced = $product->withPricing(0, 'USD');

        self::assertSame(0, $repriced->priceMinor, 'Zero price (free product) is allowed.');
        self::assertSame(ProductStatus::DRAFT, $repriced->status);
        self::assertSame(1, $repriced->version);
    }

    public function testWithPricingCanUnsetThePrice(): void
    {
        $product = self::fromRow(['price_amount_minor' => 1900, 'currency' => 'USD']);

        $unset = $product->withPricing(null, null);

        self::assertNull($unset->priceMinor);
        self::assertNull($unset->currency);
    }

    public function testMoneyFromDecimalMatchesPersistedMinorUnits(): void
    {
        // Form posts "19.00" -> Money minor units -> entity stores the int.
        $money = Money::fromDecimal('19.00', 'USD');

        $product = self::fromRow([
            'price_amount_minor' => $money->minor,
            'currency'            => $money->currency,
        ]);

        self::assertSame(1900, $product->priceMinor);
        self::assertSame('19.00', $money->toDecimalString());
    }

    public function testMoneyRejectsBadDecimalInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::fromDecimal('19.0.0', 'USD');
    }

    private static function draft(): Product
    {
        return Product::draft(
            creatorId: self::CREATOR,
            fontFamilyId: 1,
            slug: 'ghost-serif',
            displayName: 'Ghost Serif',
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private static function fromRow(array $overrides): Product
    {
        $row = array_merge([
            'creator_id'     => self::CREATOR,
            'font_family_id' => 1,
            'slug'           => 'ghost-serif',
            'display_name'   => 'Ghost Serif',
            'status'        => ProductStatus::DRAFT->value,
            'version'       => 1,
        ], $overrides);

        return Product::fromRow($row);
    }
}
