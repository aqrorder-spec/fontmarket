<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Modules\Catalog\Domain\Contracts\CollectionRepositoryInterface;
use Modules\Catalog\Domain\Entities\Collection;
use Modules\Catalog\Infrastructure\Models\CollectionProductsModel;
use Modules\Catalog\Infrastructure\Models\CollectionsModel;

/**
 * CI4 implementation of the collections curation repository (CAT-009).
 *
 * Rows are managed through the CollectionsModel; the ordered product map
 * is written through plain query-builder calls inside the calling
 * command's transaction (mirrors the TaxonomyRepository map handling).
 *
 * Read-side invariants (CAT-009 acceptance): every product projection
 * crossing this repository toward a public surface filters
 * status = published — attached drafts/suspended/archived rows are
 * silently omitted, never exposed.
 *
 * @covers CAT-009
 */
final class CollectionRepository implements CollectionRepositoryInterface
{
    private const PROJECTION = 'id, slug, title, description, is_visible, created_at, updated_at';

    public function __construct(
        private readonly CollectionsModel $model,
        private readonly CollectionProductsModel $mapModel = new CollectionProductsModel(),
    ) {
    }

    public function insert(Collection $collection): int
    {
        $this->model->insert($collection->toRow());

        return (int) $this->model->getInsertID();
    }

    public function update(Collection $collection): void
    {
        $id = $collection->id ?? throw new \InvalidArgumentException('Cannot update a collection without an id.');

        $this->model->update($id, $collection->toRow());
    }

    public function delete(int $collectionId): void
    {
        // Map rows first (FK-safe); both run inside the command's
        // transaction.
        db()->table('collection_products')->where('collection_id', $collectionId)->delete();
        $this->model->delete($collectionId);
    }

    public function findById(int $collectionId): ?Collection
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $collectionId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Collection::fromRow($row);
    }

    public function findBySlug(string $slug, bool $includeHidden = false): ?Collection
    {
        $builder = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('slug', $slug);

        if (! $includeHidden) {
            $builder->where('is_visible', 1);
        }

        $row = $builder->limit(1)->get()->getRowArray();

        return $row === null ? null : Collection::fromRow($row);
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $builder = $this->model->builder()->where('slug', $slug);

        if ($ignoreId !== null) {
            $builder->where('id !=', $ignoreId);
        }

        return $builder->limit(1)->countAllResults() > 0;
    }

    public function list(bool $includeHidden = false): array
    {
        $builder = $this->model->builder()->select(self::PROJECTION);

        if (! $includeHidden) {
            $builder->where('is_visible', 1);
        }

        $rows = $builder
            ->orderBy('title', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): Collection => Collection::fromRow($row),
            $rows,
        );
    }

    public function publishedProductCounts(): array
    {
        $rows = db()->table('collection_products')
            ->select('collection_products.collection_id AS collection_id, COUNT(*) AS total')
            ->join('products', 'products.id = collection_products.product_id', 'inner')
            ->where('products.status', 'published')
            ->groupBy('collection_products.collection_id')
            ->get()
            ->getResultArray();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['collection_id']] = (int) $row['total'];
        }

        return $counts;
    }

    public function listPublishedProductCards(int $collectionId): array
    {
        // ONE ordered statement; attached unpublished products are
        // filtered out here (CAT-009 acceptance — never exposed).
        return db()->table('collection_products')
            ->select('products.id, products.slug, products.display_name, products.price_amount_minor, products.currency, products.published_at, products.creator_id, font_families.family_name, font_families.foundry')
            ->join('products', 'products.id = collection_products.product_id', 'inner')
            ->join('font_families', 'font_families.id = products.font_family_id', 'left')
            ->where('collection_products.collection_id', $collectionId)
            ->where('products.status', 'published')
            ->orderBy('collection_products.sort_order', 'ASC')
            ->orderBy('products.id', 'ASC')
            ->get()
            ->getResultArray();
    }

    public function attachProduct(int $collectionId, int $productId): void
    {
        $next = db()->table('collection_products')
            ->select('MAX(sort_order) AS current_max')
            ->where('collection_id', $collectionId)
            ->get()
            ->getRowArray();

        // Through the map MODEL so created_at/updated_at are framework-managed.
        $this->mapModel->insert([
            'collection_id' => $collectionId,
            'product_id'    => $productId,
            'sort_order'    => (int) (($next['current_max'] ?? 0) ?: 0) + 1,
        ]);
    }

    public function detachProduct(int $collectionId, int $productId): void
    {
        db()->table('collection_products')
            ->where('collection_id', $collectionId)
            ->where('product_id', $productId)
            ->delete();
    }

    public function productAttached(int $collectionId, int $productId): bool
    {
        return db()->table('collection_products')
            ->where('collection_id', $collectionId)
            ->where('product_id', $productId)
            ->limit(1)
            ->countAllResults() > 0;
    }
}
