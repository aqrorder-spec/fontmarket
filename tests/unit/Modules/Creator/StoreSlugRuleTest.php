<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Creator;

use InvalidArgumentException;
use Modules\Creator\Domain\Entities\CreatorStore;
use Tests\Support\TestCase;

/**
 * Store slug grammar rule (CRT-002: unique slug, ASCII lowercase/dashes).
 * Uniqueness itself is a DB constraint asserted by the integration lane;
 * this unit test locks the character grammar.
 *
 * @covers CRT-002
 */
final class StoreSlugRuleTest extends TestCase
{
    /**
     * @return list<array{0: string, 1: bool, 2: string}>
     */
    public static function slugSamples(): array
    {
        return [
            ['my-store', true, 'lowercase with dash'],
            ['a', true, 'single character'],
            ['font-market-2', true, 'digits allowed'],
            ['ab0-9c', true, 'mixed letters and digits'],
            [str_repeat('a', 120), true, 'max boundary length'],
            ['', false, 'empty'],
            ['A', false, 'uppercase'],
            ['My Store', false, 'space'],
            ['my_store', false, 'underscore'],
            ['-abc', false, 'leading dash'],
            ['abc-', false, 'trailing dash'],
            ['ab--c', false, 'consecutive dashes'],
            ['café', false, 'non-ascii'],
            ['a.b', false, 'dot'],
            [str_repeat('a', 121), false, 'too long'],
        ];
    }

    /**
     * @dataProvider slugSamples
     */
    public function testSlugGrammar(string $slug, bool $expectedValid, string $label): void
    {
        if ($expectedValid) {
            CreatorStore::assertValidSlug($slug);
            self::assertTrue(true, $label);
        } else {
            $caught = null;

            try {
                CreatorStore::assertValidSlug($slug);
            } catch (InvalidArgumentException) {
                $caught = true;
            }

            self::assertNotNull($caught, sprintf('Slug "%s" (%s) must be rejected.', $slug, $label));
        }
    }

    public function testEntityConstructorRejectsInvalidSlug(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CreatorStore(
            id: null,
            userId: 7,
            slug: 'Not_Valid',
            displayName: 'Any name',
            tagline: null,
            bio: null,
            createdAt: null,
            updatedAt: null,
        );
    }

    public function testWithProfilePreservesOwnershipAnchor(): void
    {
        $store = CreatorStore::fromRow([
            'id'           => 12,
            'user_id'      => 7,
            'slug'         => 'old-slug',
            'display_name' => 'Old name',
            'tagline'      => null,
            'bio'          => null,
            'created_at'   => '2026-12-18 01:00:00',
            'updated_at'   => '2026-12-18 01:00:00',
        ]);

        $updated = $store->withProfile(
            slug: 'new-slug',
            displayName: 'New name',
            tagline: 'Fresh tagline',
            bio: 'Fresh bio',
        );

        self::assertSame(12, $updated->id);
        self::assertSame(7, $updated->userId); // ownership anchor immutable (CRT-004)
        self::assertSame('new-slug', $updated->slug);
        self::assertSame('Fresh tagline', $updated->tagline);
        self::assertSame('Old name', $store->displayName); // original untouched (immutability)
    }
}
