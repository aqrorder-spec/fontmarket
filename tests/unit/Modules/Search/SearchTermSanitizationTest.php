<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Search;

use Modules\Search\Domain\Exceptions\InvalidSearchTerm;
use Modules\Search\Domain\ValueObjects\SearchTerm;
use Tests\Support\TestCase;

/**
 * SearchTerm sanitization contract (SRC-001 input floor): control
 * characters stripped, whitespace collapsed, length bounded, blank input
 * resolves to null (filter-only search), and overlong input is rejected
 * rather than silently truncated.
 *
 * @covers SRC-001
 */
final class SearchTermSanitizationTest extends TestCase
{
    public function testTrimsSurroundingWhitespace(): void
    {
        $term = SearchTerm::fromUserInputOrNull('  Grotesk  ');

        $this->assertSame('Grotesk', $term?->value());
    }

    public function testCollapsesInternalWhitespaceRuns(): void
    {
        $term = SearchTerm::fromUserInputOrNull("Grotesk\t  Mono   Sans");

        $this->assertSame('Grotesk Mono Sans', $term?->value());
    }

    public function testStripsControlCharacters(): void
    {
        $term = SearchTerm::fromUserInputOrNull("G\x00r\x08o\x1Ftesk\x7F");

        $this->assertSame('Grotesk', $term?->value());
    }

    public function testBlankInputResolvesToNull(): void
    {
        $this->assertNull(SearchTerm::fromUserInputOrNull(''));
        $this->assertNull(SearchTerm::fromUserInputOrNull('   '));
        $this->assertNull(SearchTerm::fromUserInputOrNull("\t \n"));
    }

    public function testBlankInputThrowsFromStrictConstructor(): void
    {
        $this->expectException(InvalidSearchTerm::class);

        SearchTerm::fromUserInput('   ');
    }

    public function testOverlongInputIsRejectedNotTruncated(): void
    {
        $this->expectException(InvalidSearchTerm::class);
        $this->expectExceptionMessage('at most 120');

        SearchTerm::fromUserInput(str_repeat('a', SearchTerm::MAX_LENGTH + 1));
    }

    public function testMaxLengthBoundaryIsAccepted(): void
    {
        $term = SearchTerm::fromUserInputOrNull(str_repeat('a', SearchTerm::MAX_LENGTH));

        $this->assertSame(SearchTerm::MAX_LENGTH, $term?->length());
    }

    public function testMultibyteTermsSurviveSanitization(): void
    {
        $term = SearchTerm::fromUserInputOrNull('Fônt Náme');

        $this->assertSame('Fônt Náme', $term?->value());
        $this->assertSame(9, $term?->length());
    }

    public function testNormalizedForHashIsLowercased(): void
    {
        $term = SearchTerm::fromUserInputOrNull('Grotesk');

        $this->assertSame('grotesk', $term?->normalizedForHash());
    }
}
