<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Derived related-products read coverage (CAT-009 / PRD §16.3).
 *
 * The acceptance rule — "rekomendasi tidak boleh mengungkap produk yang
 * tidak published" — is the core assertion: siblings sharing a category or
 * a tag with the anchor surface ONLY when their own status is published.
 * Ranking is transparent: shared signals (shared category + shared tag
 * occurrences) descending, product id ascending as the deterministic
 * tiebreak; the anchor never recommends itself; the result is bounded.
 *
 * @covers CAT-009
 */
final class RelatedProductsReadTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const CREATOR = 7;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::CREATOR]);
        CatalogTestDatabase::ensureCollections();
    }

    /**
     * One product per family (products.font_family_id is UNIQUE — REA-MAP
     * §10), so every product fixture gets its own family.
     */
    private function productInOwnFamily(string $slug, string $status = 'published', array $overrides = []): int
    {
        $familyId = CatalogTestDatabase::family(sprintf('%s Family', ucfirst($slug)));

        return CatalogTestDatabase::product(self::CREATOR, $familyId, $slug, $status, $overrides);
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testOnlyPublishedSiblingsAreExposed(): void
    {
        $anchor    = $this->productInOwnFamily('rel-status-anchor', 'published');
        $published = $this->productInOwnFamily('rel-status-published', 'published');
        $draft     = $this->productInOwnFamily('rel-status-draft', 'draft');
        $submitted = $this->productInOwnFamily('rel-status-submitted', 'submitted');
        $suspended = $this->productInOwnFamily('rel-status-suspended', 'suspended');
        $archived  = $this->productInOwnFamily('rel-status-archived', 'archived');

        $categoryId = CatalogTestDatabase::category('rel-status', 'Related Status');

        // The anchor shares the category with every sibling below.
        CatalogTestDatabase::mapCategories($anchor, [$categoryId]);

        foreach ([$published, $draft, $submitted, $suspended, $archived] as $productId) {
            CatalogTestDatabase::mapCategories($productId, [$categoryId]);
        }

        $rows = DatabaseProvider::relatedProductRead()->listPublishedRelated($anchor, 10);

        self::assertSame(['rel-status-published'], array_column($rows, 'slug'));
    }

    public function testRankingIsSharedSignalsDescendingThenIdAscending(): void
    {
        $anchor = $this->productInOwnFamily('rel-rank-anchor', 'published');

        $catA = CatalogTestDatabase::category('rel-rank-cat-a', 'Rank Category A');
        $catB = CatalogTestDatabase::category('rel-rank-cat-b', 'Rank Category B');
        $tagX = CatalogTestDatabase::tag('rel-rank-tag-x', 'Rank Tag X');
        $tagY = CatalogTestDatabase::tag('rel-rank-tag-y', 'Rank Tag Y');

        // twoSignals: shares catA + catB + tagX with the anchor.
        $twoSignals = $this->productInOwnFamily('rel-rank-two', 'published');
        // oneSignalB: shares tagY only; LOWER id than oneSignalA.
        $oneSignalB = $this->productInOwnFamily('rel-rank-one-b', 'published');
        // oneSignalA: shares catA only; HIGHER id than oneSignalB.
        $oneSignalA = $this->productInOwnFamily('rel-rank-one-a', 'published');

        CatalogTestDatabase::mapCategories($anchor, [$catA, $catB]);
        CatalogTestDatabase::mapTags($anchor, [$tagX, $tagY]);

        CatalogTestDatabase::mapCategories($twoSignals, [$catA, $catB]);
        CatalogTestDatabase::mapTags($twoSignals, [$tagX]);

        CatalogTestDatabase::mapTags($oneSignalB, [$tagY]);
        CatalogTestDatabase::mapCategories($oneSignalA, [$catA]);

        $rows = DatabaseProvider::relatedProductRead()->listPublishedRelated($anchor, 10);

        self::assertSame(
            ['rel-rank-two', 'rel-rank-one-b', 'rel-rank-one-a'],
            array_column($rows, 'slug'),
            'Two shared signals first; the one-signal pair tiebreaks by product id ASC.',
        );
    }

    public function testAnchorNeverRecommendsItself(): void
    {
        $anchor  = $this->productInOwnFamily('rel-self-anchor', 'published');
        $sibling = $this->productInOwnFamily('rel-self-sibling', 'published');

        $categoryId = CatalogTestDatabase::category('rel-self', 'Related Self');

        CatalogTestDatabase::mapCategories($anchor, [$categoryId]);
        CatalogTestDatabase::mapCategories($sibling, [$categoryId]);

        $rows = DatabaseProvider::relatedProductRead()->listPublishedRelated($anchor, 10);

        self::assertSame(['rel-self-sibling'], array_column($rows, 'slug'));
    }

    public function testLimitBoundsTheResult(): void
    {
        $anchor = $this->productInOwnFamily('rel-limit-anchor', 'published');
        $categoryId = CatalogTestDatabase::category('rel-limit', 'Related Limit');

        CatalogTestDatabase::mapCategories($anchor, [$categoryId]);

        $slugs = [];

        for ($i = 1; $i <= 5; $i++) {
            $slug = sprintf('rel-limit-%d', $i);
            $productId = $this->productInOwnFamily($slug, 'published');
            CatalogTestDatabase::mapCategories($productId, [$categoryId]);
            $slugs[] = $slug;
        }

        $rows = DatabaseProvider::relatedProductRead()->listPublishedRelated($anchor, 2);

        self::assertCount(2, $rows);
        self::assertSame(array_slice($slugs, 0, 2), array_column($rows, 'slug'), 'Ties break by product id ASC inside the limit.');
    }

    public function testNoSharedSignalsYieldsEmptyResult(): void
    {
        $anchor = $this->productInOwnFamily('rel-empty-anchor', 'published');
        $this->productInOwnFamily('rel-empty-orphan', 'published');

        $rows = DatabaseProvider::relatedProductRead()->listPublishedRelated($anchor, 10);

        self::assertSame([], $rows);
    }

    public function testProjectionCarriesCardColumns(): void
    {
        $anchor  = $this->productInOwnFamily('rel-proj-anchor', 'published');
        $sibling = $this->productInOwnFamily('rel-proj-sibling', 'published', [
            'price_amount_minor' => 45000,
            'currency'           => 'USD',
        ]);

        $categoryId = CatalogTestDatabase::category('rel-proj', 'Related Projection');

        CatalogTestDatabase::mapCategories($anchor, [$categoryId]);
        CatalogTestDatabase::mapCategories($sibling, [$categoryId]);

        $rows = DatabaseProvider::relatedProductRead()->listPublishedRelated($anchor, 10);

        self::assertCount(1, $rows);
        self::assertSame(45000, (int) $rows[0]['price_amount_minor']);
        self::assertSame('USD', (string) $rows[0]['currency']);
        self::assertSame('Rel-proj-sibling Family', (string) $rows[0]['family_name']);
        self::assertSame(self::CREATOR, (int) $rows[0]['creator_id']);
    }
}
