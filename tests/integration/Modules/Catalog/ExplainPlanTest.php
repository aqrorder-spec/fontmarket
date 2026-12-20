<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use Modules\Catalog\Domain\Enums\ProductStatus;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Phase-6 performance evidence lane (EXPLAIN plans — the reconciliation
 * doc's open agent-side evidence field): the hot catalog read statements
 * must use indexes, never full table scans, on BOTH drivers (local SQLite
 * / CI MySQL 8.4).
 *
 * Statements covered (the render-path hot set at 1/10/max rows is already
 * covered by RenderPathZeroCallsTest — this lane proves the PLANS):
 *
 *   1. public listing base (products by status, joined projection);
 *   2. related-products derivation — category side (m1 by product id,
 *      m2 by category id);
 *   3. related-products derivation — tag side (t1/t2);
 *   4. collection detail ordered read (collection_products by
 *      (collection_id, sort_order) joined to products by PK);
 *   5. collection published-count grouped read.
 *
 * Assertion is driver-portable:
 *   - MySQL: EXPLAIN row `type` must not be 'ALL' (full table scan);
 *   - SQLite: EXPLAIN QUERY PLAN detail must use an index — a SCAN
 *     without 'USING' fails.
 *
 * This lane found and fixed a real gap: the map joins scanned the map
 * tables for category/tag lookups on SQLite (PK serves product_id only) —
 * fixed by AddTaxonomyMapIndexes (2026-12-20-163000).
 *
 * @covers CAT-009 (related/collections read paths)
 */
final class ExplainPlanTest extends TestCase
{
    private const CREATOR = 7;

    protected function setUp(): void
    {
        parent::setUp();

        // Full staging through the runner namespace path: CatalogTables +
        // ProductLicenseOptions + Collections + the map indexes, exactly
        // like the production `migrate --all` order.
        CatalogTestDatabase::stageAll([self::CREATOR]);
        CatalogTestDatabase::ensureCollections();

        // Rows so the planners bind real cardinalities.
        $anchor = $this->productInOwnFamily('explain-anchor', 'published');
        $this->productInOwnFamily('explain-sibling', 'published');
        $second = $this->productInOwnFamily('explain-second', 'published');

        $categoryId = CatalogTestDatabase::category('explain-cat', 'Explain Category');
        $tagId      = CatalogTestDatabase::tag('explain-tag', 'Explain Tag');

        CatalogTestDatabase::mapCategories($anchor, [$categoryId]);
        CatalogTestDatabase::mapCategories($second, [$categoryId]);
        CatalogTestDatabase::mapTags($anchor, [$tagId]);

        $collectionId = CatalogTestDatabase::collection('explain-collection', 'Explain Collection');
        CatalogTestDatabase::attachToCollection($collectionId, $anchor, 1);
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    /**
     * One product per family (products.font_family_id is UNIQUE — REA-MAP
     * §10), so every product fixture gets its own family.
     */
    private function productInOwnFamily(string $slug, string $status = 'published'): int
    {
        $familyId = CatalogTestDatabase::family(sprintf('%s Family', ucfirst($slug)));

        return CatalogTestDatabase::product(self::CREATOR, $familyId, $slug, $status);
    }

    public function testPublicListingBaseUsesIndexes(): void
    {
        $sql = db()->table('products')
            ->select('products.id, products.slug, products.display_name, products.published_at, font_families.family_name')
            ->join('font_families', 'font_families.id = products.font_family_id', 'left')
            ->where('products.status', ProductStatus::PUBLISHED->value)
            ->orderBy('products.published_at', 'DESC')
            ->getCompiledSelect();

        $this->assertPlansUseIndexes('public listing base', $sql);
    }

    public function testRelatedDerivationCategorySideUsesIndexes(): void
    {
        $sql = 'SELECT m2.product_id FROM '
            . db()->prefixTable('product_category_map')
            . ' m1 JOIN ' . db()->prefixTable('product_category_map')
            . ' m2 ON m2.category_id = m1.category_id WHERE m1.product_id = 1';

        $this->assertPlansUseIndexes('related category side', $sql);
    }

    public function testRelatedDerivationTagSideUsesIndexes(): void
    {
        $sql = 'SELECT t2.product_id FROM '
            . db()->prefixTable('product_tag_map')
            . ' t1 JOIN ' . db()->prefixTable('product_tag_map')
            . ' t2 ON t2.tag_id = t1.tag_id WHERE t1.product_id = 1';

        $this->assertPlansUseIndexes('related tag side', $sql);
    }

    public function testCollectionOrderedReadUsesIndexes(): void
    {
        $sql = db()->table('collection_products')
            ->select('collection_products.sort_order, products.slug, products.display_name')
            ->join('products', 'products.id = collection_products.product_id', 'inner')
            ->where('collection_products.collection_id', 1)
            ->where('products.status', ProductStatus::PUBLISHED->value)
            ->orderBy('collection_products.sort_order', 'ASC')
            ->getCompiledSelect();

        $this->assertPlansUseIndexes('collection ordered read', $sql);
    }

    public function testCollectionCountReadUsesIndexes(): void
    {
        $sql = db()->table('collection_products')
            ->select('collection_products.collection_id, COUNT(*) AS total')
            ->join('products', 'products.id = collection_products.product_id', 'inner')
            ->where('products.status', ProductStatus::PUBLISHED->value)
            ->groupBy('collection_products.collection_id')
            ->getCompiledSelect();

        $this->assertPlansUseIndexes('collection published count', $sql);
    }

    /**
     * Driver-portable index-usage assertion over an EXPLAIN of $sql.
     *
     * MySQL: every EXPLAIN row's access type must not be 'ALL' (a full
     * table scan). SQLite: every QUERY PLAN detail must use an index — a
     * SCAN that does not name an index fails.
     */
    private function assertPlansUseIndexes(string $label, string $sql): void
    {
        $driver = db()->DBDriver;

        if ($driver === 'MySQLi') {
            $rows = db()->query('EXPLAIN ' . $sql)->getResultArray();

            foreach ($rows as $row) {
                $type = (string) ($row['type'] ?? '');

                self::assertNotSame(
                    'ALL',
                    $type,
                    sprintf('%s: MySQL full table scan on table "%s" — index missing.', $label, (string) ($row['table'] ?? '?')),
                );
            }

            return;
        }

        if ($driver === 'SQLite3') {
            $rows = db()->query('EXPLAIN QUERY PLAN ' . $sql)->getResultArray();

            self::assertNotSame([], $rows, sprintf('%s: no plan rows returned.', $label));

            foreach ($rows as $row) {
                $detail = (string) ($row['detail'] ?? '');

                $isScanWithoutIndex = (str_contains($detail, 'SCAN'))
                    && ! str_contains($detail, 'USING');

                self::assertFalse(
                    $isScanWithoutIndex,
                    sprintf('%s: SQLite full table scan ("%s") — index missing.', $label, $detail),
                );
            }

            return;
        }

        self::fail(sprintf('Unsupported driver %s for the EXPLAIN lane.', $driver));
    }
}
