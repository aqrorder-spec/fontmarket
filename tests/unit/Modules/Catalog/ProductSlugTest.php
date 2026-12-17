<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Catalog;

use Modules\Catalog\Domain\ValueObjects\ProductSlug;
use Tests\Support\TestCase;

/**
 * Product slug value object (CAT-001: unique url-safe slug; format enforced
 * here, uniqueness by the repository + unique index).
 *
 * @covers CAT-001
 */
final class ProductSlugTest extends TestCase
{
    public function testAcceptsUrlSafeSlugs(): void
    {
        foreach (['interstate', 'interstate-serif', 'font-2', 'a', 'abc-123-def'] as $slug) {
            self::assertSame($slug, ProductSlug::fromString($slug)->value);
            self::assertTrue(ProductSlug::isValid($slug));
        }
    }

    public function testRejectsUppercaseAndSpaces(): void
    {
        foreach (['Interstate', 'inter state', 'inter state serif'] as $slug) {
            self::assertFalse(ProductSlug::isValid($slug));

            $this->expectException(\InvalidArgumentException::class);
            ProductSlug::fromString($slug);
        }
    }

    public function testRejectsLeadingTrailingAndDoubleDashes(): void
    {
        foreach (['-interstate', 'interstate-', 'inter--state'] as $slug) {
            self::assertFalse(ProductSlug::isValid($slug));

            $this->expectException(\InvalidArgumentException::class);
            ProductSlug::fromString($slug);
        }
    }

    public function testRejectsEmptySlug(): void
    {
        self::assertFalse(ProductSlug::isValid(''));

        $this->expectException(\InvalidArgumentException::class);
        ProductSlug::fromString('');
    }

    public function testRejectsOverlongSlugs(): void
    {
        $tooLong = str_repeat('a', ProductSlug::MAX_LENGTH + 1);

        self::assertFalse(ProductSlug::isValid($tooLong));

        $this->expectException(\InvalidArgumentException::class);
        ProductSlug::fromString($tooLong);
    }

    public function testStringCastRoundsTrips(): void
    {
        $slug = ProductSlug::fromString('ghost-serif-2');

        self::assertSame('ghost-serif-2', (string) $slug);
    }
}
