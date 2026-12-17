<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Search;

use InvalidArgumentException;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchFilters;
use Tests\Support\TestCase;

/**
 * SearchCriteria contract (SRC-003): exhaustive sort allowlist (unknown
 * sorts rejected via Common\Pagination\PageRequest), bounded page size
 * with enforced caps, default criteria shape, and blank-term behavior.
 *
 * @covers SRC-003
 */
final class SearchCriteriaTest extends TestCase
{
    public function testSortAllowlistIsExhaustive(): void
    {
        $this->assertSame(
            ['relevance', 'price_asc', 'price_desc', 'newest'],
            SearchCriteria::SORTS,
        );
        $this->assertSame('relevance', SearchCriteria::DEFAULT_SORT);
    }

    public function testUnknownSortIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not allowed');

        SearchCriteria::fromQuery(['sort' => 'popularity', 'q' => 'grotesk']);
    }

    public function testEveryAllowlistedSortIsAccepted(): void
    {
        foreach (SearchCriteria::SORTS as $sort) {
            $criteria = SearchCriteria::fromQuery(['sort' => $sort]);

            $this->assertSame($sort, $criteria->page()->sort);
        }
    }

    public function testPerPageIsCappedAtTheKernelMaximum(): void
    {
        $criteria = SearchCriteria::fromQuery(['perPage' => '9999']);

        $this->assertSame(100, $criteria->page()->perPage);
    }

    public function testZeroPerPageFallsBackToTheKernelDefault(): void
    {
        $criteria = SearchCriteria::fromQuery(['perPage' => '0']);

        $this->assertSame(24, $criteria->page()->perPage);
    }

    public function testNegativePageIsFlooredToFirstPage(): void
    {
        $criteria = SearchCriteria::fromQuery(['page' => '-5']);

        $this->assertSame(1, $criteria->page()->page);
        $this->assertSame(0, $criteria->page()->offset());
    }

    public function testOffsetFollowsBoundedPage(): void
    {
        $criteria = SearchCriteria::fromQuery(['page' => '3', 'perPage' => '24']);

        $this->assertSame(48, $criteria->page()->offset());
    }

    public function testBlankTermYieldsNoTermButKeepsFilters(): void
    {
        $criteria = SearchCriteria::fromQuery(['q' => '   ', 'classification' => 'serif']);

        $this->assertNull($criteria->term());
        $this->assertSame('serif', $criteria->filters()->classification);
        $this->assertTrue($criteria->hasUserConstraints());
    }

    public function testDefaultCriteriaCarriesNoConstraints(): void
    {
        $criteria = SearchCriteria::default();

        $this->assertNull($criteria->term());
        $this->assertTrue($criteria->filters()->isEmpty());
        $this->assertFalse($criteria->hasUserConstraints());
        $this->assertSame(SearchCriteria::DEFAULT_SORT, $criteria->page()->sort);
        $this->assertSame(1, $criteria->page()->page);
    }

    public function testClassificationAllowlistMatchesThePrdAttributeList(): void
    {
        $this->assertSame(
            ['serif', 'sans', 'mono', 'display', 'script', 'handwriting', 'variable', 'other'],
            SearchFilters::ALLOWED_CLASSIFICATIONS,
        );
    }
}
