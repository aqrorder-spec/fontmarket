<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Search;

use Modules\Search\Domain\Exceptions\InvalidSearchFilter;
use Modules\Search\Domain\ValueObjects\SearchFilters;
use Tests\Support\TestCase;

/**
 * SearchFilters validation floor (SRC-002): classification allowlist,
 * taxonomy slug shape, integer minor-unit price bounds, inverted-range
 * rejection, and absent-value drop-out.
 *
 * @covers SRC-002
 */
final class SearchFiltersTest extends TestCase
{
    public function testAbsentValuesDropOut(): void
    {
        $filters = SearchFilters::fromUserInput([]);

        $this->assertTrue($filters->isEmpty());
        $this->assertSame([], $filters->toArray());
    }

    public function testEveryAllowlistedClassificationIsAccepted(): void
    {
        foreach (SearchFilters::ALLOWED_CLASSIFICATIONS as $classification) {
            $filters = SearchFilters::fromUserInput(['classification' => $classification]);

            $this->assertSame($classification, $filters->classification);
        }
    }

    public function testUnknownClassificationIsRejected(): void
    {
        $this->expectException(InvalidSearchFilter::class);
        $this->expectExceptionMessage('not an allowed value');

        SearchFilters::fromUserInput(['classification' => 'grunge']);
    }

    public function testSlugShapeIsEnforced(): void
    {
        $this->expectException(InvalidSearchFilter::class);

        SearchFilters::fromUserInput(['category' => 'Not A Slug!']);
    }

    public function testPriceBoundsAreIntegerMinorUnits(): void
    {
        $filters = SearchFilters::fromUserInput(['price_min' => '1999', 'price_max' => '3500']);

        $this->assertSame(1999, $filters->priceMinMinor);
        $this->assertSame(3500, $filters->priceMaxMinor);
        $this->assertSame(['price_min' => 1999, 'price_max' => 3500], $filters->toArray());
    }

    public function testNegativeOrFractionalPriceIsRejected(): void
    {
        foreach (['-1', '19.99', '12,00', 'abc'] as $bad) {
            try {
                SearchFilters::fromUserInput(['price_min' => $bad]);
                $this->fail(sprintf('Price bound "%s" must be rejected.', $bad));
            } catch (InvalidSearchFilter) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInvertedPriceRangeIsRejected(): void
    {
        $this->expectException(InvalidSearchFilter::class);
        $this->expectExceptionMessage('inverted');

        SearchFilters::fromUserInput(['price_min' => '3500', 'price_max' => '1999']);
    }

    public function testSingleSidedPriceBoundsAreAllowed(): void
    {
        $minOnly = SearchFilters::fromUserInput(['price_min' => '1000']);
        $maxOnly = SearchFilters::fromUserInput(['price_max' => '2000']);

        $this->assertSame(1000, $minOnly->priceMinMinor);
        $this->assertNull($minOnly->priceMaxMinor);
        $this->assertNull($maxOnly->priceMinMinor);
        $this->assertSame(2000, $maxOnly->priceMaxMinor);
    }

    public function testCombinedFiltersMapToArray(): void
    {
        $filters = SearchFilters::fromUserInput([
            'classification' => 'serif',
            'category'       => 'display',
            'tag'            => 'editorial',
            'style'          => 'bold',
            'price_min'      => '1000',
        ]);

        $this->assertSame(
            [
                'classification' => 'serif',
                'category'       => 'display',
                'tag'            => 'editorial',
                'style'          => 'bold',
                'price_min'      => 1000,
            ],
            $filters->toArray(),
        );
    }
}
