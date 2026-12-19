<?php

declare(strict_types=1);

namespace Modules\Search\Infrastructure\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\ConnectionInterface;
use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchFilters;
use Modules\Search\Domain\ValueObjects\SearchTerm;

/**
 * Read-model projection over the CATALOG module's tables (SRC-001/002/003).
 *
 * ⚠ CROSS-MODULE PROJECTION READ — sanctioned MVP search projection
 * (task/ADR-0009/REA-MAP §3: "no own tables — DB search projection"): this
 * repository reads Catalog-owned tables READ-ONLY through the query
 * builder and never writes to them (PRD §8.3). It does NOT use any
 * Catalog Model class — only the shared database connection.
 *
 * ALL Catalog table/column assumptions live in this file as constants —
 * the single reconciliation point with the Catalog module's migration
 * (RECONCILED 2026-12-18 against 2026-12-18-020000_CreateCatalogTables.php):
 *   products(id, creator_id, font_family_id, slug, display_name,
 *            short_description, full_description, price_amount_minor,
 *            currency, status, published_at)
 *   font_families(id, family_name, foundry)           — join via products.font_family_id
 *   font_metadata(id, font_family_id, classification) — join via products.font_family_id
 *   categories(id, slug) / product_category_map(product_id, category_id)
 *   tags(id, slug)        / product_tag_map(product_id, tag_id)
 *   font_styles(id, font_family_id, style)
 *   FULLTEXT index: products(display_name, short_description,
 *                            full_description) — MySQL only
 *
 * Composition contract (SRC-002 acceptance): every active filter is
 * composed into ONE query-builder expression; eligibility (status =
 * 'published') is always applied. Deterministic order with a stable id
 * tie-breaker (SRC-003); bounded pagination via Common\Pagination.
 *
 * applyFilters()/applyOrder() are public composition surfaces exercised by
 * the unit-lane fake-builder tests (no query is executed there).
 *
 * @covers SRC-001 SRC-002 SRC-003
 */
final class PublishedProductProjection
{
    // ----------------------------------------------------------------
    // Catalog table/column assumptions (single reconciliation point)
    // ----------------------------------------------------------------

    private const TABLE_PRODUCTS = 'products';
    private const TABLE_FONT_FAMILIES = 'font_families';
    private const TABLE_FONT_METADATA = 'font_metadata';
    private const TABLE_CATEGORIES = 'categories';
    private const TABLE_PRODUCT_CATEGORY_MAP = 'product_category_map';
    private const TABLE_TAGS = 'tags';
    private const TABLE_PRODUCT_TAG_MAP = 'product_tag_map';
    private const TABLE_FONT_STYLES = 'font_styles';

    private const COL_ID = 'products.id';
    private const COL_DISPLAY_NAME = 'products.display_name';
    private const COL_FONT_FAMILY_ID = 'products.font_family_id';
    private const COL_FAMILY_NAME = 'ff.family_name';
    private const COL_FOUNDRY = 'ff.foundry';
    private const COL_SHORT_DESCRIPTION = 'products.short_description';
    private const COL_FULL_DESCRIPTION = 'products.full_description';
    private const COL_CLASSIFICATION = 'fm.classification';
    private const COL_STATUS = 'products.status';
    private const COL_AMOUNT_MINOR = 'products.price_amount_minor';
    private const COL_PUBLISHED_AT = 'products.published_at';

    /**
     * Text columns the Catalog FULLTEXT index covers (products table only:
     * display_name, short_description, full_description — exactly the index
     * the 2026-12-18-0200 migration creates). Referenced by the MySQL
     * adapter to build MATCH ... AGAINST.
     *
     * @return list<string>
     */
    public static function fulltextColumns(): array
    {
        return [
            self::COL_DISPLAY_NAME,
            self::COL_SHORT_DESCRIPTION,
            self::COL_FULL_DESCRIPTION,
        ];
    }

    /**
     * Term-matchable text columns for the non-MySQL LIKE fallback — the
     * FULLTEXT columns plus the joined font_families identity columns so
     * SRC-001 "by ... creator/foundry" stays searchable on every platform
     * (the FULLTEXT branch ORs these columns in explicitly, since the
     * products index does not cover them). Qualified names — the base
     * joins must be applied before use.
     *
     * @return list<string>
     */
    public static function termLikeColumns(): array
    {
        return [
            self::COL_DISPLAY_NAME,
            self::COL_SHORT_DESCRIPTION,
            self::COL_FULL_DESCRIPTION,
            self::COL_FAMILY_NAME,
            self::COL_FOUNDRY,
        ];
    }

    /** Only published products are eligible results (SRC-001 acceptance). */
    private const STATUS_PUBLISHED = 'published';

    /**
     * Base identity joins every projection query needs: font_families
     * (family_name/foundry live there, joined through products.
     * font_family_id) and font_metadata (classification; LEFT — a family
     * without a metadata row still projects, classification NULL).
     */
    private function applyBaseJoins(BaseBuilder $builder): void
    {
        $builder->join(self::TABLE_FONT_FAMILIES . ' ff', 'ff.id = products.font_family_id', 'INNER');
        $builder->join(self::TABLE_FONT_METADATA . ' fm', 'fm.font_family_id = products.font_family_id', 'LEFT');
    }

    /** Explicit projection — never SELECT * (PRD §27.2 rule 3).
     *  Column qualifiers MUST use the applyBaseJoins() aliases (ff/fm):
     *  protecting `font_families.family_name` to `db_font_families` while
     *  the table is aliased `ff` is a hard "no such column" error on
     *  SQLite (and invalid ANSI SQL on every engine).
     */
    private const PROJECTION = 'products.id, products.creator_id, products.slug, products.display_name, '
        . 'ff.family_name, ff.foundry, products.short_description, fm.classification, '
        . 'products.price_amount_minor, products.currency, products.published_at';

    public function __construct(
        private readonly ConnectionInterface $connection,
    ) {
    }

    /**
     * Compose and execute the search query; returns raw projection rows in
     * one PageResult envelope (count + page).
     *
     * @param null|callable(BaseBuilder): void $applyTermMatching adapter-owned
     *                                        term predicate (FULLTEXT MATCH or
     *                                        LIKE fallback); applied to both
     *                                        the count and the fetch builder
     * @param bool $relevanceScoreOrder true when the adapter selected a
     *                                   relevance_score column and the sort
     *                                   should order by it
     *
     * @return PageResult<array<string, mixed>>
     */
    public function searchRows(SearchCriteria $criteria, ?callable $applyTermMatching = null, bool $relevanceScoreOrder = false): PageResult
    {
        $pageRequest = $criteria->page();

        $total = (int) $this->compose(function (BaseBuilder $builder) use ($criteria, $applyTermMatching): void {
            $this->applyBaseJoins($builder);
            $this->applyFilters($builder, $criteria);

            if ($applyTermMatching !== null) {
                $applyTermMatching($builder);
            }
        })->countAllResults();

        $rows = $this->compose(function (BaseBuilder $builder) use ($criteria, $applyTermMatching, $relevanceScoreOrder, $pageRequest): void {
            $this->applyBaseJoins($builder);
            $builder->select(self::PROJECTION);

            $this->applyFilters($builder, $criteria);

            if ($applyTermMatching !== null) {
                // The adapter's predicate also selects its relevance_score
                // expression when it orders by it (single owner of that column).
                $applyTermMatching($builder);
            }

            $this->applyOrder($builder, $criteria->page()->sort, $relevanceScoreOrder);

            $builder->limit($pageRequest->perPage, $pageRequest->offset());
        })->get()->getResultArray();

        return new PageResult($rows, $pageRequest->page, $pageRequest->perPage, $total);
    }

    /**
     * Prefix suggestions over the product display name (published only).
     *
     * @return list<array<string, mixed>>
     */
    public function prefixNameRows(SearchTerm $term, int $limit): array
    {
        $builder = $this->builder();
        $this->applyBaseJoins($builder);

        return $builder
            ->select(self::PROJECTION)
            ->where(self::COL_STATUS, self::STATUS_PUBLISHED)
            ->like(self::COL_DISPLAY_NAME, $term->value(), 'after')
            ->orderBy(self::COL_PUBLISHED_AT, 'DESC')
            ->orderBy(self::COL_ID, 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }

    /**
     * Eligibility + filter composition (public: fake-builder unit tests
     * assert the composed predicate set without executing SQL).
     *
     * Every active filter is applied conjunctively in the single builder —
     * the "one consistent, indexed query" contract of SRC-002.
     */
    public function applyFilters(BaseBuilder $builder, SearchCriteria $criteria): void
    {
        // SRC-001 acceptance: only published+eligible products ever surface.
        $builder->where(self::COL_STATUS, self::STATUS_PUBLISHED);

        $filters = $criteria->filters();

        if ($filters->classification !== null) {
            $builder->where(self::COL_CLASSIFICATION, $filters->classification);
        }

        if ($filters->categorySlug !== null) {
            $builder->join(self::TABLE_PRODUCT_CATEGORY_MAP . ' pcm', 'pcm.product_id = products.id', 'INNER');
            $builder->join(self::TABLE_CATEGORIES . ' c', 'c.id = pcm.category_id', 'INNER');
            $builder->where('c.slug', $filters->categorySlug);
        }

        if ($filters->tagSlug !== null) {
            $builder->join(self::TABLE_PRODUCT_TAG_MAP . ' ptm', 'ptm.product_id = products.id', 'INNER');
            $builder->join(self::TABLE_TAGS . ' t', 't.id = ptm.tag_id', 'INNER');
            $builder->where('t.slug', $filters->tagSlug);
        }

        if ($filters->styleDescriptor !== null) {
            // font_styles are keyed by font_family_id in the Catalog schema
            // (not product_id) — match through the product's family.
            // Raw fragment: EVERY table reference must be prefixed manually
            // (raw where() strings bypass CI4 prefixing — "no such table"
            // / "no such column" on the prefixed SQLite test lane).
            $builder->where(
                'EXISTS (SELECT 1 FROM ' . $this->connection->prefixTable(self::TABLE_FONT_STYLES)
                . ' fs WHERE fs.font_family_id = ' . $this->connection->prefixTable('products')
                . '.font_family_id AND fs.style = '
                . $this->connection->escape($filters->styleDescriptor) . ')',
                null,
                false,
            );
        }

        if ($filters->priceMinMinor !== null) {
            $builder->where(self::COL_AMOUNT_MINOR . ' >=', $filters->priceMinMinor);
        }

        if ($filters->priceMaxMinor !== null) {
            $builder->where(self::COL_AMOUNT_MINOR . ' <=', $filters->priceMaxMinor);
        }
    }

    /**
     * Sort mapping (public: unit-tested composition surface). Allowlist
     * already enforced by PageRequest; unknown values are rejected here as
     * defense in depth (License repository pattern).
     */
    public function applyOrder(BaseBuilder $builder, string $sort, bool $relevanceScoreOrder): void
    {
        if ($sort === SearchCriteria::SORT_RELEVANCE) {
            // Relevance is only meaningful when the adapter produced a score
            // (FULLTEXT + term); otherwise deterministically fall back to the
            // newest ordering (documented; never a random/unstable order).
            if ($relevanceScoreOrder) {
                $builder->orderBy('relevance_score', 'DESC');
                $builder->orderBy(self::COL_ID, 'ASC');

                return;
            }

            $this->orderNewest($builder);

            return;
        }

        if ($sort === SearchCriteria::SORT_PRICE_ASC) {
            $builder->orderBy(self::COL_AMOUNT_MINOR, 'ASC');
            $builder->orderBy(self::COL_ID, 'ASC');

            return;
        }

        if ($sort === SearchCriteria::SORT_PRICE_DESC) {
            $builder->orderBy(self::COL_AMOUNT_MINOR, 'DESC');
            $builder->orderBy(self::COL_ID, 'DESC');

            return;
        }

        if ($sort === SearchCriteria::SORT_NEWEST) {
            $this->orderNewest($builder);

            return;
        }

        throw new \InvalidArgumentException(sprintf('Sort "%s" is not allowed.', $sort));
    }

    /**
     * @param callable(BaseBuilder): void $compose
     */
    private function compose(callable $compose): BaseBuilder
    {
        $builder = $this->builder();
        $compose($builder);

        // The builder is returned so the caller chains ->get()/
        // ->countAllResults() — returning the callback's (void) result made
        // every chained call hit "Call to a member function get() on null".
        return $builder;
    }

    private function orderNewest(BaseBuilder $builder): void
    {
        $builder->orderBy(self::COL_PUBLISHED_AT, 'DESC');
        $builder->orderBy(self::COL_ID, 'DESC');
    }

    private function builder(): BaseBuilder
    {
        /** @var BaseBuilder $tableBuilder table() is fluent but always builder-typed here */
        $tableBuilder = $this->connection->table(self::TABLE_PRODUCTS);

        return $tableBuilder;
    }
}
