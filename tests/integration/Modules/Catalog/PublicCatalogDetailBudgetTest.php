<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Catalog\Application\Queries\PublicCatalogQuery;
use Modules\Catalog\Infrastructure\DatabaseProvider as CatalogDatabaseProvider;
use Modules\License\Infrastructure\DatabaseProvider as LicenseDatabaseProvider;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\CountingFontStyleRepository;
use Tests\Support\Catalog\CountingLicenseOptionQuery;
use Tests\Support\Catalog\CountingProductLicenseOptionRepository;
use Tests\Support\Catalog\CountingRelatedProductRead;
use Tests\Support\TestCase;

/**
 * ERN-4 regression gate (external audit P1-1): the PUBLIC detail-page read
 * budget is FIXED and independent of the product's option/style counts.
 *
 * The full detail projection = 8 repository reads: product row, styles,
 * metadata, options, ONE batched license-template read (findMany), mapped
 * categories, mapped tags, and the CAT-009 related-fonts read (ONE derived
 * shared-signal statement, published siblings only). The three
 * N-variable seams (license templates, options, styles) are wrapped in
 * counting spies; under the pre-fix code the license seam fanned out into
 * one find() PER OPTION — the bound must stay constant now, at every
 * option/style shape.
 *
 * Runs on both DB lanes (local SQLite / CI MySQL 8.4): fixture rows honor
 * the product_license_options FK, so template ids are always seeded.
 *
 * @covers CAT-006 CAT-007 (public detail projection read budget)
 */
final class PublicCatalogDetailBudgetTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const CREATOR = 7;

    /** Template ids 61..68 (68 is staged INACTIVE — findMany has no activity filter, mirroring find()). */
    private const TEMPLATE_IDS = [61, 62, 63, 64, 65, 66, 67, 68];

    private CountingLicenseOptionQuery $licenseTemplates;

    private CountingProductLicenseOptionRepository $options;

    private CountingFontStyleRepository $styles;

    private CountingRelatedProductRead $relatedRead;

    private PublicCatalogQuery $query;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::CREATOR]);
        $this->seedTemplates();

        $this->licenseTemplates = new CountingLicenseOptionQuery(
            LicenseDatabaseProvider::licenseOptionQuery(),
        );
        $this->options = new CountingProductLicenseOptionRepository(
            CatalogDatabaseProvider::productLicenseOptionRepository(),
        );
        $this->styles = new CountingFontStyleRepository(
            CatalogDatabaseProvider::fontStyleRepository(),
        );
        $this->relatedRead = new CountingRelatedProductRead(
            CatalogDatabaseProvider::relatedProductRead(),
        );

        $this->query = new PublicCatalogQuery(
            CatalogDatabaseProvider::productRepository(),
            $this->styles,
            CatalogDatabaseProvider::fontMetadataRepository(),
            CatalogDatabaseProvider::taxonomyRepository(),
            $this->options,
            $this->licenseTemplates,
            $this->relatedRead,
        );
    }

    protected function tearDown(): void
    {
        // Rows only (shared persistent schema; Tests\Support\Table::truncateMaster()).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    /**
     * @dataProvider detailShapes
     */
    public function testDetailReadBudgetIsIndependentOfOptionAndStyleCounts(int $optionCount, int $styleCount): void
    {
        $this->seedProduct($optionCount, $styleCount);

        $this->licenseTemplates->reset();
        $this->options->reset();
        $this->styles->reset();
        $this->relatedRead->reset();

        $detail = $this->query->findPublishedBySlug('budget-published');

        self::assertNotNull($detail, 'The seeded published product must resolve.');

        // CAT-009: exactly ONE derived related-fonts read on the detail —
        // regardless of how many siblings share categories/tags.
        self::assertSame(1, $this->relatedRead->callsOf('listPublishedRelated'));

        // The bound: exactly ONE batched license-template read and ZERO
        // per-option find() fan-out — at every option/style shape.
        self::assertSame(
            1,
            $this->licenseTemplates->callsOf('findMany'),
            sprintf('%d options: one batched license-template read expected.', $optionCount),
        );
        self::assertSame(
            0,
            $this->licenseTemplates->callsOf('find'),
            sprintf('%d options: per-option find() fan-out must not happen.', $optionCount),
        );
        self::assertSame(
            0,
            $this->licenseTemplates->callsOf('listActive'),
            'The detail projection never lists all active templates.',
        );

        // One options read and one styles read — regardless of row counts.
        self::assertSame(1, $this->options->callsOf('listByProduct'));
        self::assertSame(1, $this->styles->callsOf('listByFamily'));

        // Row-level correctness is unaffected by the batching: every option
        // resolves its template name (68 is inactive — findMany, like find(),
        // carries no activity filter on the detail path).
        self::assertCount($optionCount, $detail->licenseOptions);
        self::assertCount($styleCount, $detail->styles);

        foreach ($detail->licenseOptions as $option) {
            self::assertSame(
                sprintf('License %d', (int) $option['license_template_id']),
                $option['template_name'],
                'template_name must resolve through the batched seam read.',
            );
        }
    }

    public function testDetailWithoutOptionsIssuesNoLicenseTemplateRead(): void
    {
        $this->seedProduct(0, 2);

        $this->licenseTemplates->reset();
        $this->options->reset();
        $this->styles->reset();
        $this->relatedRead->reset();

        $detail = $this->query->findPublishedBySlug('budget-published');

        self::assertNotNull($detail);
        self::assertSame(0, $this->licenseTemplates->callsOf('findMany'), 'No template ids -> no seam read at all.');
        self::assertSame(0, $this->licenseTemplates->callsOf('find'));
        self::assertSame(1, $this->options->callsOf('listByProduct'));
        self::assertSame(1, $this->styles->callsOf('listByFamily'));
        self::assertSame(1, $this->relatedRead->callsOf('listPublishedRelated'), 'The related read runs once on every detail (empty result is a valid result).');
        self::assertSame([], $detail->licenseOptions);
        self::assertSame([], $detail->relatedProducts, 'No shared category/tag siblings seeded -> no relatives.');
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function detailShapes(): array
    {
        return [
            '1 option / 1 style'   => [1, 1],
            '2 options / 3 styles' => [2, 3],
            '4 options / 6 styles' => [4, 6],
            '8 options / 2 styles' => [8, 2],
        ];
    }

    private function seedTemplates(): void
    {
        foreach (self::TEMPLATE_IDS as $index => $id) {
            // 68 (last) staged inactive: the detail path resolves names for
            // inactive templates too (parity with the seam's find()).
            CatalogTestDatabase::licenseTemplate($id, [
                'name'      => sprintf('License %d', $id),
                'is_active' => $id === self::TEMPLATE_IDS[count(self::TEMPLATE_IDS) - 1] ? 0 : 1,
            ]);
        }
    }

    private function seedProduct(int $optionCount, int $styleCount): void
    {
        $familyId = CatalogTestDatabase::family('Budget Serif Family');
        CatalogTestDatabase::metadata($familyId);

        $productId = CatalogTestDatabase::product(self::CREATOR, $familyId, 'budget-published', 'published');

        for ($styleIndex = 0; $styleIndex < $styleCount; $styleIndex++) {
            CatalogTestDatabase::style($familyId, sprintf('Budget %d', $styleIndex), $styleIndex);
        }

        for ($optionIndex = 0; $optionIndex < $optionCount; $optionIndex++) {
            $templateId = self::TEMPLATE_IDS[$optionIndex % count(self::TEMPLATE_IDS)];

            CatalogTestDatabase::licenseOption($productId, $templateId);
        }
    }
}
