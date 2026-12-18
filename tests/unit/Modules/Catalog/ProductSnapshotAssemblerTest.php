<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Catalog;

use Modules\Catalog\Application\Commands\ProductSnapshotAssembler;
use Modules\Catalog\Domain\Entities\FontFamily;
use Modules\Catalog\Domain\Entities\FontMetadata;
use Modules\Catalog\Domain\Entities\FontStyle;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Tests\Support\TestCase;

/**
 * Product version snapshot document (CAT-008: "Snapshot perubahan penting
 * dapat ditelusuri" — important changes stay traceable through the
 * snapshot recorded at every version).
 *
 * @covers CAT-008
 */
final class ProductSnapshotAssemblerTest extends TestCase
{
    public function testSnapshotCapturesTheWholeAggregate(): void
    {
        $product = self::publishedProduct();
        $family  = FontFamily::fromRow(['id' => 1, 'family_name' => 'Ghost Serif', 'foundry' => 'Ghost Foundry']);
        $styles  = [
            FontStyle::fromRow(['id' => 1, 'font_family_id' => 1, 'name' => 'Regular', 'sort_order' => 1]),
            FontStyle::fromRow(['id' => 2, 'font_family_id' => 1, 'name' => 'Bold', 'sort_order' => 2]),
        ];
        $metadata = FontMetadata::draft(1, 'serif', source: \Modules\Catalog\Domain\Enums\MetadataSource::CREATOR_INPUT);
        $options  = [
            ProductLicenseOption::draft(11, 21, 4900, true, true),
        ];

        $snapshot = ProductSnapshotAssembler::assemble(
            $product,
            $family,
            $styles,
            $metadata,
            [['id' => 3, 'slug' => 'serif', 'name' => 'Serif']],
            [['id' => 4, 'slug' => 'display', 'name' => 'Display']],
            $options,
        );

        self::assertSame(11, $snapshot['product_id']);
        self::assertSame(7, $snapshot['creator_id']);
        self::assertSame(3, $snapshot['version']);
        self::assertSame('published', $snapshot['status']);
        self::assertSame('ghost-serif', $snapshot['slug']);
        self::assertSame('Ghost Serif Display', $snapshot['display_name']);
        self::assertSame(['amount_minor' => 1900, 'currency' => 'USD'], $snapshot['price']);
        self::assertSame('2026-12-18 12:00:00', $snapshot['published_at']);
        self::assertSame(['family_name' => 'Ghost Serif', 'foundry' => 'Ghost Foundry'], $snapshot['family']);
        self::assertCount(2, $snapshot['styles']);
        self::assertSame('Regular', $snapshot['styles'][0]['name']);
        self::assertSame('creator_input', $snapshot['metadata']['metadata_source']);
        self::assertSame([['id' => 3, 'slug' => 'serif', 'name' => 'Serif']], $snapshot['categories']);
        self::assertSame([['id' => 4, 'slug' => 'display', 'name' => 'Display']], $snapshot['tags']);
        self::assertSame(21, $snapshot['license_options'][0]['license_template_id']);
        self::assertSame(4900, $snapshot['license_options'][0]['price_override']);
        self::assertTrue($snapshot['license_options'][0]['is_default']);
    }

    public function testSnapshotSurvivesMissingFamilyAndMetadata(): void
    {
        $snapshot = ProductSnapshotAssembler::assemble(
            self::draftProduct(),
            null,
            [],
            null,
            [],
            [],
            [],
        );

        // Defensive shape: a null family/metadata never breaks the trace row.
        self::assertNull($snapshot['family']['family_name']);
        self::assertNull($snapshot['metadata']);
        self::assertSame([], $snapshot['styles']);
        self::assertSame([], $snapshot['license_options']);
        self::assertSame('draft', $snapshot['status']);
        self::assertSame(1, $snapshot['version']);
    }

    private static function publishedProduct(): Product
    {
        return Product::fromRow([
            'id'                 => 11,
            'creator_id'        => 7,
            'font_family_id'    => 1,
            'slug'               => 'ghost-serif',
            'display_name'      => 'Ghost Serif Display',
            'short_description' => 'Ghostly serif family',
            'price_amount_minor' => 1900,
            'currency'          => 'USD',
            'status'            => ProductStatus::PUBLISHED->value,
            'version'           => 3,
            'published_at'      => '2026-12-18 12:00:00',
        ]);
    }

    private static function draftProduct(): Product
    {
        return Product::draft(
            creatorId: 7,
            fontFamilyId: 1,
            slug: 'ghost-serif-draft',
            displayName: 'Ghost Serif Draft',
        );
    }
}
