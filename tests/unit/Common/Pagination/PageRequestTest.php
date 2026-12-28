<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Pagination;

use Common\Pagination\PageRequest;
use InvalidArgumentException;
use Tests\Support\TestCase;

/**
 * Server-side pagination contract (PRD §27.2 rules 6-7, PERF-DATA-01;
 * SECURITY-HARNESS layer F "Bound request body, pagination"; E2E-ESC
 * pagination P1 rows): page >= 1, perPage clamped to 1..100 with the 24
 * default, sort allowlist enforced by hard rejection, and the offset
 * math every repository limit() relies on. All 16 list controllers
 * parse through this single value object (session-13 survey), so the
 * contract is proven ONCE here for every storefront/creator/admin list.
 *
 * @covers PRD-27.2
 */
final class PageRequestTest extends TestCase
{
    public function testDefaultsAreBoundedAndExplicit(): void
    {
        $page = PageRequest::fromQuery([], ['newest'], 'newest');

        $this->assertSame(1, $page->page);
        $this->assertSame(PageRequest::DEFAULT_PER_PAGE, $page->perPage);
        $this->assertSame('newest', $page->sort);
        $this->assertSame(0, $page->offset());
    }

    public function testSubOnePageAndPerPageNormalizeToSafeFloors(): void
    {
        $page = PageRequest::fromQuery(
            ['page' => '0', 'perPage' => '-5'],
            ['newest'],
            'newest',
        );

        $this->assertSame(1, $page->page, 'page=0 must normalize to 1');
        $this->assertSame(
            PageRequest::DEFAULT_PER_PAGE,
            $page->perPage,
            'perPage<1 must normalize to the default, not 0 (an unbounded/empty window)',
        );
    }

    public function testOversizedPerPageIsClampedToTheCeiling(): void
    {
        $page = PageRequest::fromQuery(
            ['page' => '2', 'perPage' => '10000'],
            ['newest'],
            'newest',
        );

        $this->assertSame(PageRequest::MAX_PER_PAGE, $page->perPage);
        $this->assertSame(
            (2 - 1) * PageRequest::MAX_PER_PAGE,
            $page->offset(),
            'offset must follow the CLAMPED perPage',
        );
    }

    /**
     * PM3-SHARED-01 (PM-AUD-03): a 20-digit `page` passes `is_natural`
     * (ctype_digit), `(int)` saturates to PHP_INT_MAX, and the offset
     * multiplication overflowed to a float — a TypeError out of a readonly
     * value object on every paginated endpoint (18 callers). The clamp is
     * the perPage clamp's sibling.
     */
    public function testAHugePageIsClampedSoTheOffsetStaysAnInt(): void
    {
        $page = PageRequest::fromQuery(
            ['page' => '99999999999999999999', 'perPage' => '100'],
            ['newest'],
            'newest',
        );

        $this->assertSame(PageRequest::MAX_PAGE, $page->page);
        $this->assertIsInt($page->offset());
        $this->assertSame((PageRequest::MAX_PAGE - 1) * 100, $page->offset());
    }

    public function testNonAllowlistedSortIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Sort "id; DROP TABLE products" is not allowed.');

        PageRequest::fromQuery(
            ['sort' => 'id; DROP TABLE products'],
            ['newest', 'price_asc'],
            'newest',
        );
    }

    public function testEmptySortFallsBackToDefaultAndEmptyAllowlistAccepts(): void
    {
        $page = PageRequest::fromQuery([], ['newest', 'price_asc'], 'newest');

        $this->assertSame('newest', $page->sort);

        // Empty allowlist = caller accepts any sort (trusted internal
        // callers only); the parser must not choke.
        $unfiltered = PageRequest::fromQuery(['sort' => 'whatever'], [], 'default');

        $this->assertSame('whatever', $unfiltered->sort);
    }

    public function testDirectConstructionKeepsTheSameInvariants(): void
    {
        // of() is the non-HTTP lane (tests, background queries) — trusted
        // callers; the clamps deliberately do NOT re-run there.
        $page = PageRequest::of(3, 50, 'newest');

        $this->assertSame(3, $page->page);
        $this->assertSame(50, $page->perPage);
        $this->assertSame(100, $page->offset());
    }
}
