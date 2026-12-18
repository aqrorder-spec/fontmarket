<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Catalog\Application\Commands\SaveFontMetadata;
use Modules\Catalog\Application\Commands\SetProductPricing;
use Modules\Catalog\Application\Commands\UpdateProduct;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\SpyAuditWriter;
use Tests\Support\Catalog\StubLicenseOptionQuery;
use Tests\Support\TestCase;

/**
 * Product change trace (CAT-008): every persisted product write produces a
 * new aggregate version + an immutable product_versions snapshot row with
 * actor + summary (+ reason on transitions) — creation included.
 *
 * @covers CAT-006 CAT-008
 */
final class ProductVersionHistoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const CREATOR = 7;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::CREATOR]);
        CatalogTestDatabase::licenseTemplate(21);

        $this->audit = new SpyAuditWriter();
    }

    public function testCreationRecordsVersionOne(): void
    {
        $productId = $this->createDraft('hist-created', 'Created Family');

        $rows = db()->table('product_versions')->where('product_id', $productId)->get()->getResultArray();

        self::assertCount(1, $rows);
        self::assertSame('1', (string) $rows[0]['version']);
        self::assertSame('draft', (string) $rows[0]['status']);
        self::assertSame('product created (draft)', (string) $rows[0]['change_summary']);
        self::assertSame('7', (string) $rows[0]['changed_by']);

        $snapshot = json_decode((string) $rows[0]['snapshot'], true);

        self::assertSame('hist-created', $snapshot['slug']);
        self::assertSame('Created Family', $snapshot['family']['family_name']);
    }

    public function testDetailUpdatePricingsAndMetadataEachAppendVersions(): void
    {
        $productId = $this->createDraft('hist-multi', 'Multi Family');

        $this->updateProduct()->handle($this->creator(), $productId, [
            'displayName' => 'Multi Renamed',
            'familyName'  => 'Multi Family',
        ]);

        $this->pricing()->handle(
            $this->creator(),
            $productId,
            ['priceMinor' => 1900, 'currency' => 'USD'],
            [
                ['templateId' => 21, 'priceOverrideMinor' => 4900, 'isDefault' => true],
            ],
        );

        $this->metadata()->handle($this->creator(), $productId, [
            'classification'      => 'sans',
            'supportedLanguages'  => ['en', 'id'],
        ]);

        $rows = db()->table('product_versions')
            ->where('product_id', $productId)
            ->orderBy('version', 'ASC')
            ->get()
            ->getResultArray();

        self::assertCount(4, $rows, 'Creation + update + pricing + metadata each record one version row.');

        $summaries = array_map(
            static fn (array $row): string => (string) $row['change_summary'],
            $rows,
        );

        self::assertSame([
            'product created (draft)',
            'product details updated',
            'pricing and license options updated',
            'font metadata updated',
        ], $summaries);

        // products.version mirrors the newest history row.
        $productRow = db()->table('products')->select('version, price_amount_minor, currency')
            ->where('id', $productId)->get()->getRowArray();

        self::assertSame('4', (string) $productRow['version']);
        self::assertSame('1900', (string) $productRow['price_amount_minor']);
        self::assertSame('USD', (string) $productRow['currency']);

        // The pricing snapshot carries the option row (CAT-006 trace).
        $pricingSnapshot = json_decode((string) $rows[2]['snapshot'], true);

        self::assertSame(1900, $pricingSnapshot['price']['amount_minor']);
        self::assertSame('USD', $pricingSnapshot['price']['currency']);
        self::assertSame(21, $pricingSnapshot['license_options'][0]['license_template_id']);
        self::assertSame(4900, $pricingSnapshot['license_options'][0]['price_override']);

        // The metadata snapshot records the source stamp (CAT-004).
        $metadataSnapshot = json_decode((string) $rows[3]['snapshot'], true);

        self::assertSame('creator_input', $metadataSnapshot['metadata']['metadata_source']);
        self::assertSame(['en', 'id'], $metadataSnapshot['metadata']['supported_languages']);
    }

    public function testStyleChangesAppendVersionsWithOrderedStyles(): void
    {
        $productId = $this->createDraft('hist-styles', 'Styles Family');

        CatalogCommandsFactory::addFontStyle($this->audit)->handle($this->creator(), $productId, ['name' => 'Bold']);
        CatalogCommandsFactory::addFontStyle($this->audit)->handle($this->creator(), $productId, ['name' => 'Regular']);

        $rows = db()->table('product_versions')
            ->where('product_id', $productId)
            ->orderBy('version', 'ASC')
            ->get()
            ->getResultArray();

        self::assertCount(3, $rows);

        $snapshot = json_decode((string) $rows[2]['snapshot'], true);

        self::assertSame('Bold', $snapshot['styles'][0]['name'], 'Styles land in display order (CAT-002).');
        self::assertSame('Regular', $snapshot['styles'][1]['name']);
    }

    public function testPricingRejectsUnknownAndInactiveTemplatesThroughTheLicenseSeam(): void
    {
        $productId = $this->createDraft('hist-seam', 'Seam Family');

        // Frozen seam: template 999 is unknown → InvalidLicenseOption.
        try {
            $this->pricing()->handle(
                $this->creator(),
                $productId,
                ['priceMinor' => 100, 'currency' => 'USD'],
                [['templateId' => 999]],
            );
            $this->fail('InvalidLicenseOption was expected.');
        } catch (\Modules\Catalog\Domain\Exceptions\InvalidLicenseOption $exception) {
            self::assertStringContainsString('does not exist', $exception->getMessage());
        }

        // Frozen seam: template 22 is deactivated → InvalidLicenseOption.
        try {
            $this->pricing()->handle(
                $this->creator(),
                $productId,
                ['priceMinor' => 100, 'currency' => 'USD'],
                [['templateId' => 22]],
            );
            $this->fail('InvalidLicenseOption was expected.');
        } catch (\Modules\Catalog\Domain\Exceptions\InvalidLicenseOption $exception) {
            self::assertStringContainsString('deactivated', $exception->getMessage());
        }

        // No write happened: no version rows beyond creation, no options.
        $versionRows = db()->table('product_versions')->where('product_id', $productId)->countAllResults();
        $optionRows  = db()->table('product_license_options')->where('product_id', $productId)->countAllResults();

        self::assertSame(1, $versionRows, 'Rejected writes record no version row.');
        self::assertSame(0, $optionRows);
    }

    public function testMetadataRejectsInvalidJsonShapes(): void
    {
        $productId = $this->createDraft('hist-json', 'Json Family');

        // Map-shaped glyph coverage cannot be fed as a list field.
        $this->expectException(\InvalidArgumentException::class);

        $this->metadata()->handle($this->creator(), $productId, [
            'classification'      => 'sans',
            'supportedLanguages'  => ['en', 12],
        ]);
    }

    private function createDraft(string $slug, string $familyName): int
    {
        return CatalogCommandsFactory::createProduct($this->audit)->handle(
            $this->creator(),
            [
                'slug'           => $slug,
                'displayName'    => sprintf('%s Display', $familyName),
                'familyName'     => $familyName,
                'foundry'        => 'Ghost Foundry',
            ],
        );
    }

    private function updateProduct(): UpdateProduct
    {
        return CatalogCommandsFactory::updateProduct($this->audit);
    }

    private function pricing(): SetProductPricing
    {
        return CatalogCommandsFactory::setProductPricing(
            new StubLicenseOptionQuery([
                ['id' => 21, 'name' => 'License 21', 'is_active' => true],
                ['id' => 22, 'name' => 'License 22', 'is_active' => false],
            ]),
            $this->audit,
        );
    }

    private function metadata(): SaveFontMetadata
    {
        return CatalogCommandsFactory::saveFontMetadata($this->audit);
    }

    private function creator(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(self::CREATOR, ['creator'], [
            \Common\Authorization\Permissions::CATALOG_PRODUCTS_MANAGE,
        ]);
    }
}
