<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Pagination\PageRequest;
use Modules\Catalog\Application\Queries\PublicCatalogQuery;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\StubLicenseOptionQuery;
use Tests\Support\TestCase;

/**
 * Public catalog visibility (CAT-001/CAT-007): the public read seam
 * (PublishedProductQueryInterface) exposes ONLY products whose status is
 * published — the sole eligible status (REA-MAP invariant 1; "approved+"
 * is implicit because published is reachable only through approved).
 * Drafts and every other status are invisible, including by direct slug.
 *
 * @covers CAT-001 CAT-003 CAT-007
 */
final class PublicCatalogVisibilityTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private PublicCatalogQuery $publicQuery;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([7]);

        $this->publicQuery = new PublicCatalogQuery(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontStyleRepository(),
            DatabaseProvider::fontMetadataRepository(),
            DatabaseProvider::taxonomyRepository(),
            DatabaseProvider::productLicenseOptionRepository(),
            // Seeded stub: template 21 active (resolves 'License 21' on the
            // public detail), 22 inactive — mirrors the frozen License seam.
            new StubLicenseOptionQuery([
                ['id' => 21, 'name' => 'License 21'],
                ['id' => 22, 'name' => 'License 22', 'is_active' => false],
            ]),
            // CAT-009: the derived related-fonts seam (shared category/tag
            // siblings, published-only).
            DatabaseProvider::relatedProductRead(),
        );

        $this->stageProductMatrix();
    }

    public function testPublicListingShowsOnlyPublished(): void
    {
        $page = $this->publicQuery->listPublished([], PageRequest::of(1, 24, 'newest'));

        self::assertSame(1, $page->total);

        $card = $page->items[0];

        self::assertSame('pub-published', $card->slug);
        self::assertSame('Published Family', $card->familyName);
    }

    public function testDraftIsInvisiblePublicly(): void
    {
        self::assertNull($this->publicQuery->findPublishedBySlug('pub-draft'), 'CAT-001: drafts never appear in the public catalog.');
    }

    public function testEveryNonPublishedStatusIsInvisiblePublicly(): void
    {
        foreach ([
            'pub-submitted', 'pub-under-review', 'pub-changes',
            'pub-approved', 'pub-suspended', 'pub-rejected', 'pub-archived',
        ] as $slug) {
            self::assertNull(
                $this->publicQuery->findPublishedBySlug($slug),
                sprintf('%s must not resolve publicly (only published is eligible).', $slug),
            );
        }
    }

    public function testPublishedDetailResolvesWithAggregate(): void
    {
        $detail = $this->publicQuery->findPublishedBySlug('pub-published');

        self::assertNotNull($detail);

        $payload = $detail->toArray();

        self::assertSame('published', (string) $payload['product']['status']);
        self::assertSame('Published Family', $payload['family_name']);
        self::assertSame('Regular', $payload['styles'][0]['name'] ?? null, 'Styles travel with the detail (CAT-002).');
        self::assertSame('creator_input', $payload['metadata']['metadata_source'] ?? null, 'Metadata source travels with the detail (CAT-004).');
        self::assertSame('Serif', $payload['categories'][0]['name'] ?? null, 'Category mapping travels with the detail (CAT-003).');
        self::assertSame('License 21', $payload['license_options'][0]['template_name'] ?? null, 'Active license options resolve template names via the frozen License seam (CAT-006).');
    }

    public function testInactiveLicenseOptionsStayHiddenOnThePublicDetail(): void
    {
        $detail = $this->publicQuery->findPublishedBySlug('pub-published');

        $templateIds = array_map(
            static fn (array $option): int => (int) ($option['license_template_id'] ?? 0),
            $detail->toArray()['license_options'],
        );

        self::assertContains(21, $templateIds);
        self::assertNotContains(22, $templateIds, 'Inactive options never surface to buyers (CAT-006).');
    }

    public function testCategoryFilterNarrowsThePublicListing(): void
    {
        // The published product is mapped to category 'serif'; this (also
        // published-eligible) control product is not — staged HERE so the
        // no-filter listing test counts exactly one published product.
        $otherFamily = CatalogTestDatabase::family('Other Published Family');
        CatalogTestDatabase::product(7, $otherFamily, 'pub-other', 'published', ['published_at' => '2026-12-18 11:30:00']);

        // The published product is mapped to category 'serif'; the (also
        // published-eligible) second product is not. Filter = CAT-003.
        $page = $this->publicQuery->listPublished(
            ['categorySlug' => 'serif'],
            PageRequest::of(1, 24, 'newest'),
        );

        self::assertSame(1, $page->total);
        self::assertSame('pub-published', $page->items[0]->slug);

        $empty = $this->publicQuery->listPublished(
            ['categorySlug' => 'sans'],
            PageRequest::of(1, 24, 'newest'),
        );

        self::assertSame(0, $empty->total);
    }

    public function testTagFilterNarrowsThePublicListing(): void
    {
        $page = $this->publicQuery->listPublished(
            ['tagSlug' => 'bestseller'],
            PageRequest::of(1, 24, 'newest'),
        );

        self::assertSame(1, $page->total);
        self::assertSame('pub-published', $page->items[0]->slug);
    }

    /**
     * Stage one product per status; the published one carries the full
     * aggregate (styles, metadata, taxonomy, options).
     */
    private function stageProductMatrix(): void
    {
        // FK parents for the license options below (license templates 21/22).
        CatalogTestDatabase::licenseTemplate(21);
        CatalogTestDatabase::licenseTemplate(22);

        $statuses = [
            'pub-draft'        => 'draft',
            'pub-submitted'    => 'submitted',
            'pub-under-review' => 'under_review',
            'pub-changes'      => 'changes_requested',
            'pub-approved'     => 'approved',
            'pub-published'    => 'published',
            'pub-suspended'    => 'suspended',
            'pub-rejected'     => 'rejected',
            'pub-archived'     => 'archived',
        ];

        foreach ($statuses as $slug => $status) {
            $familyName = $slug === 'pub-published'
                ? 'Published Family'
                : sprintf('%s Family', $slug);

            $familyId  = CatalogTestDatabase::family($familyName);
            $productId = CatalogTestDatabase::product(7, $familyId, $slug, $status);

            if ($status !== 'published') {
                continue;
            }

            CatalogTestDatabase::style($familyId, 'Regular', 1);
            CatalogTestDatabase::metadata($familyId, ['classification' => 'serif']);
            CatalogTestDatabase::category('serif', 'Serif');
            CatalogTestDatabase::tag('bestseller', 'Bestseller');
            CatalogTestDatabase::mapCategories($productId, [CatalogTestDatabase::category('serif', 'Serif')]);
            CatalogTestDatabase::mapTags($productId, [CatalogTestDatabase::tag('bestseller', 'Bestseller')]);
            CatalogTestDatabase::licenseOption($productId, 21, ['price_override' => 4900, 'is_default' => 1]);
            CatalogTestDatabase::licenseOption($productId, 22, ['is_active' => 0]);

            db()->table('products')->where('id', $productId)->update(['published_at' => '2026-12-18 11:00:00']);
        }
    }
}
