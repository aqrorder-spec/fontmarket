<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Common\Persistence\UniqueKeyViolation;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Exceptions\ProductSlugTaken;
use Modules\Catalog\Infrastructure\Models\ProductsModel;

/**
 * CI4 implementation of the product repository (CAT-001..009).
 *
 * Every read uses an EXPLICIT column projection (PRD §27.2 rule 3 — no
 * SELECT * on known read paths) with deterministic id tie-breakers;
 * listing projections join font_families so family identity travels with
 * the product rows. Writes go through the model's allowed-field protection
 * + timestamps.
 *
 * Public reads (listPublished / findPublishedBySlug) are status-gated to
 * `published` (CAT-007 / REA-MAP invariant 1); no caller can opt out.
 *
 * @covers CAT-001 CAT-003 CAT-007
 */
final class ProductRepository implements ProductRepositoryInterface
{
    /** Joined projection used by every listing/detail read path. */
    private const PROJECTION = 'products.id, products.creator_id, products.font_family_id, '
        . 'products.slug, products.display_name, products.short_description, products.full_description, '
        . 'products.design_story, products.usage_notes, products.price_amount_minor, products.currency, '
        . 'products.status, products.version, products.published_at, products.archived_at, '
        . 'products.created_at, products.updated_at, '
        . 'font_families.family_name, font_families.foundry';

    /** Sort allowlist -> column map (validated upstream by PageRequest). */
    private const SORT_COLUMNS = [
        'newest' => 'products.published_at',
        'name'   => 'products.display_name',
        'id'     => 'products.id',
        'updated' => 'products.updated_at',
    ];

    public function __construct(private readonly ProductsModel $model)
    {
    }

    public function insert(Product $product): int
    {
        $row = $product->toRow() + [
            'creator_id'     => $product->creatorId,
            'font_family_id' => $product->fontFamilyId,
        ];

        // PM3-CAT-02 (PM-AUD-03): the racing duplicate's translation — both
        // CI4 shapes. The command's slugExists pre-check is check-then-insert;
        // products.slug is the floor. Classify the constraint death, VERIFY by
        // the anchor re-read, answer the typed ProductSlugTaken the command
        // already promises; every other shape (and every unverified signal)
        // rethrows unchanged (fail-closed — the PM2-LIC-03 arms).
        try {
            $this->model->insert($row);
        } catch (DatabaseException $collision) {
            if (UniqueKeyViolation::onTable($collision, 'products') && $this->slugExists($product->slugValue())) {
                throw ProductSlugTaken::forSlug($product->slugValue());
            }

            throw $collision;
        }

        $id = (int) $this->model->getInsertID();

        if ($id <= 0) {
            // The default production/child posture: the insert failed
            // SILENTLY (insertID 0). The anchor re-read is the only
            // discriminator — a taken slug answers typed, anything else fails
            // loudly (never a phantom id 0).
            if ($this->slugExists($product->slugValue())) {
                throw ProductSlugTaken::forSlug($product->slugValue());
            }

            throw new \RuntimeException('products insert failed; no typed anchor matched.');
        }

        return $id;
    }

    public function update(Product $product, int $expectedVersion): bool
    {
        $id = $product->id ?? throw new \InvalidArgumentException('Cannot update a product without an id.');

        // PM3-CAT-01 (PM-AUD-03): the explicit optimistic lock — the UPDATE
        // carries the READ version (products.version already existed for the
        // snapshot history). The row always changes (the version bumps), so a
        // zero-row verdict is always the raced row: never corruption, and
        // now never a raw death either (RecordProductVersion answers typed).
        // The predicate rides the model's own builder so the update keeps
        // its field protection and timestamp handling.
        $builder = $this->model->builder();
        $builder->where('version', $expectedVersion);

        $this->model->update($id, $product->toRow());

        // The verdict off the model's own (shared default) connection — BaseBuilder::$db is protected.
        return db()->affectedRows() === 1;
    }

    public function findById(int $id): ?Product
    {
        /** @var Product|null $product entity via model returnType + reconstruct() seam */
        $product = $this->model->find($id);

        return $product instanceof Product ? $product : null;
    }

    public function findBySlug(string $slug): ?Product
    {
        $row = $this->builder()
            ->select(self::PROJECTION)
            ->join('font_families', 'font_families.id = products.font_family_id', 'left')
            ->where('products.slug', $slug)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Product::fromRow($row);
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $builder = $this->model->builder();
        $builder->where('slug', $slug);

        if ($ignoreId !== null) {
            $builder->where('id !=', $ignoreId);
        }

        return $builder->limit(1)->countAllResults() > 0;
    }

    public function listPublished(array $filters, PageRequest $page): PageResult
    {
        $where = ['products.status' => ProductStatus::PUBLISHED->value];

        // CAT-003 filters: category/tag slugs validated through the map
        // tables; q is a LIKE fallback until the Search module lands (the
        // builder escapes the term, including wildcards, per CI4 semantics).
        if (! empty($filters['categorySlug'])) {
            $where['categories.slug'] = (string) $filters['categorySlug'];
        }

        if (! empty($filters['tagSlug'])) {
            $where['tags.slug'] = (string) $filters['tagSlug'];
        }

        $total = $this->countJoined($where, $filters);

        $builder = $this->listBuilder($filters);
        $this->applyWhere($builder, $where, $filters);

        $sort = self::SORT_COLUMNS[$page->sort] ?? self::SORT_COLUMNS['newest'];

        $rows = $builder
            ->orderBy($sort, $page->sort === 'name' ? 'ASC' : 'DESC')
            ->orderBy('products.id', 'ASC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        return new PageResult($rows, $page->page, $page->perPage, $total);
    }

    public function findPublishedBySlug(string $slug): ?array
    {
        $row = $this->listBuilder([])
            ->where('products.slug', $slug)
            ->where('products.status', ProductStatus::PUBLISHED->value)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row;
    }

    public function findPublishedById(int $productId): ?array
    {
        $row = $this->listBuilder([])
            ->where('products.id', $productId)
            ->where('products.status', ProductStatus::PUBLISHED->value)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row;
    }

    public function findPublishedByIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $rows = $this->listBuilder([])
            ->whereIn('products.id', array_map('intval', $productIds))
            ->where('products.status', ProductStatus::PUBLISHED->value)
            ->get()
            ->getResultArray();

        $keyed = [];

        foreach ($rows as $row) {
            $keyed[(int) $row['id']] = $row;
        }

        return $keyed;
    }

    public function listByCreator(int $creatorUserId, PageRequest $page, ?array $statuses = null): PageResult
    {
        $countBuilder = $this->model->builder()->where('products.creator_id', $creatorUserId);

        if ($statuses !== null) {
            $countBuilder->whereIn('products.status', $statuses);
        }

        $total = $countBuilder->countAllResults();

        $builder = $this->builder()
            ->select(self::PROJECTION)
            ->join('font_families', 'font_families.id = products.font_family_id', 'left')
            ->where('products.creator_id', $creatorUserId);

        if ($statuses !== null) {
            $builder->whereIn('products.status', $statuses);
        }

        // PM-RIDER-03 (PM3-CAT-06): the allowlisted sort key is HONORED —
        // 'updated' (the default) stays updated_at DESC, id DESC; 'id'
        // orders by id DESC (the previously accepted-but-ignored key).
        $sortColumn = self::SORT_COLUMNS[$page->sort] ?? self::SORT_COLUMNS['updated'];

        $rows = $builder
            ->orderBy($sortColumn, 'DESC')
            ->orderBy('products.id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        return new PageResult($rows, $page->page, $page->perPage, $total);
    }

    public function listForModeration(array $statuses, PageRequest $page): PageResult
    {
        $total = $this->builder()
            ->whereIn('products.status', $statuses)
            ->countAllResults();

        // PM-RIDER-03 (PM3-CAT-06): the queue's allowlisted sort key is
        // HONORED — 'updated' (the default) keeps the documented
        // oldest-first queue order (updated_at ASC, the owner note);
        // 'id' orders by id ASC. Previously both keys were accepted and
        // ignored.
        $sortColumn = self::SORT_COLUMNS[$page->sort] ?? self::SORT_COLUMNS['updated'];

        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->join('font_families', 'font_families.id = products.font_family_id', 'left')
            ->whereIn('products.status', $statuses)
            ->orderBy($sortColumn, 'ASC')
            ->orderBy('products.id', 'ASC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        return new PageResult($rows, $page->page, $page->perPage, $total);
    }

    // ------------------------------------------------------------------
    // Shared query helpers
    // ------------------------------------------------------------------

    /**
     * Listing/detail base builder with the taxonomy joins for CAT-003
     * filtering. Fresh builder per call (no shared state).
     */
    private function listBuilder(array $filters): \CodeIgniter\Database\BaseBuilder
    {
        $builder = $this->builder()
            ->select(self::PROJECTION)
            ->join('font_families', 'font_families.id = products.font_family_id', 'left');

        if (! empty($filters['categorySlug'])) {
            $builder->join('product_category_map', 'product_category_map.product_id = products.id', 'inner')
                ->join('categories', 'categories.id = product_category_map.category_id', 'inner');
        }

        if (! empty($filters['tagSlug'])) {
            $builder->join('product_tag_map', 'product_tag_map.product_id = products.id', 'inner')
                ->join('tags', 'tags.id = product_tag_map.tag_id', 'inner');
        }

        return $builder;
    }

    /**
     * @param array<string, string>  $where
     * @param array<string, string> $filters
     */
    private function applyWhere(\CodeIgniter\Database\BaseBuilder $builder, array $where, array $filters): void
    {
        foreach ($where as $column => $value) {
            $builder->where($column, $value);
        }

        if (! empty($filters['q'])) {
            $term = (string) $filters['q'];

            $builder
                ->groupStart()
                ->like('products.display_name', $term)
                ->orLike('font_families.family_name', $term)
                ->groupEnd();
        }
    }

    /**
     * @param array<string, string> $where
     * @param array<string, string> $filters
     */
    private function countJoined(array $where, array $filters): int
    {
        $builder = $this->listBuilder($filters);
        $this->applyWhere($builder, $where, $filters);

        return $builder->countAllResults();
    }

    private function builder(): \CodeIgniter\Database\BaseBuilder
    {
        return $this->model->builder();
    }
}
