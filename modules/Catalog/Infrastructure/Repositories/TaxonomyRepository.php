<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Common\Persistence\UniqueKeyViolation;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Domain\Exceptions\InvalidTaxonomyValue;
use Modules\Catalog\Domain\Entities\Category;
use Modules\Catalog\Domain\Entities\Tag;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Catalog\Infrastructure\Models\CategoriesModel;
use Modules\Catalog\Infrastructure\Models\TagsModel;

/**
 * CI4 implementation of the taxonomy repository (CAT-003): categories and
 * tags lookup tables plus the product map tables (product_category_map /
 * product_tag_map). Rows are never deleted — deactivation is is_active.
 *
 * Both kinds share the shape; the TaxonomyType discriminator selects the
 * table. Map tables are written through plain query-builder calls (single
 * write path, no models needed — mirrors the Creator module's
 * creator_profiles pattern).
 *
 * @covers CAT-003
 */
final class TaxonomyRepository implements TaxonomyRepositoryInterface
{
    private const PROJECTION = 'id, slug, name, is_active, created_at, updated_at';

    /** PM-RIDER-03 (PM3-CAT-06): the taxonomy list's read ceiling. */
    private const LIST_LIMIT = 500;

    public function __construct(
        private readonly CategoriesModel $categories,
        private readonly TagsModel $tags,
    ) {
    }

    public function insert(TaxonomyType $type, Category|Tag $value): int
    {
        $model = $this->modelFor($type);
        $table = $type === TaxonomyType::CATEGORY ? 'categories' : 'tags';

        // PM3-CAT-02: the racing duplicate on the value's slug — both CI4
        // shapes, verified by the anchor re-read (the ProductRepository arms).
        try {
            $model->insert($value->toRow());
        } catch (DatabaseException $collision) {
            if (UniqueKeyViolation::onTable($collision, $table) && $this->slugExists($type, $value->slug)) {
                throw InvalidTaxonomyValue::slugTaken($type, $value->slug);
            }

            throw $collision;
        }

        $id = (int) $model->getInsertID();

        if ($id <= 0) {
            if ($this->slugExists($type, $value->slug)) {
                throw InvalidTaxonomyValue::slugTaken($type, $value->slug);
            }

            throw new \RuntimeException($table . ' insert failed; no typed anchor matched.');
        }

        return $id;
    }

    public function update(TaxonomyType $type, Category|Tag $value): void
    {
        $id = $value->id ?? throw new \InvalidArgumentException('Cannot update a taxonomy value without an id.');

        $this->modelFor($type)->update($id, $value->toRow());
    }

    public function findById(TaxonomyType $type, int $id): Category|Tag|null
    {
        $row = $this->tableFor($type)
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : $this->hydrate($type, $row);
    }

    public function findBySlug(TaxonomyType $type, string $slug): Category|Tag|null
    {
        $row = $this->tableFor($type)
            ->select(self::PROJECTION)
            ->where('slug', $slug)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : $this->hydrate($type, $row);
    }

    public function slugExists(TaxonomyType $type, string $slug, ?int $ignoreId = null): bool
    {
        $builder = $this->tableFor($type);
        $builder->where('slug', $slug);

        if ($ignoreId !== null) {
            $builder->where('id !=', $ignoreId);
        }

        return $builder->limit(1)->countAllResults() > 0;
    }

    public function list(TaxonomyType $type, bool $includeInactive = false): array
    {
        $builder = $this->tableFor($type)
            ->select(self::PROJECTION);

        if (! $includeInactive) {
            $builder->where('is_active', 1);
        }

        // PM-RIDER-03 (PM3-CAT-06): the read is BOUNDED — LIMIT 500
        // (self::LIST_LIMIT). The unbounded taxonomy list fed every
        // taxonomy selector; a real taxonomy never approaches the ceiling.
        $rows = $builder
            ->orderBy('name', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): Category|Tag => $type === TaxonomyType::CATEGORY
                ? Category::fromRow($row)
                : Tag::fromRow($row),
            $rows,
        );
    }

    public function activeIds(TaxonomyType $type, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->tableFor($type)
            ->select('id')
            ->whereIn('id', array_values(array_unique($ids)))
            ->where('is_active', 1)
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): int => (int) $row['id'],
            $rows,
        );
    }

    public function assignToProduct(int $productId, array $categoryIds, array $tagIds): void
    {
        // Replace-both semantics inside the caller's transaction.
        db()->table('product_category_map')->where('product_id', $productId)->delete();
        db()->table('product_tag_map')->where('product_id', $productId)->delete();

        if ($categoryIds !== []) {
            db()->table('product_category_map')->insertBatch(
                array_map(
                    static fn (int $categoryId): array => [
                        'product_id'  => $productId,
                        'category_id' => $categoryId,
                    ],
                    $categoryIds,
                ),
            );
        }

        if ($tagIds !== []) {
            db()->table('product_tag_map')->insertBatch(
                array_map(
                    static fn (int $tagId): array => [
                        'product_id' => $productId,
                        'tag_id'     => $tagId,
                    ],
                    $tagIds,
                ),
            );
        }
    }

    public function categoriesForProduct(int $productId): array
    {
        return db()->table('categories')
            ->select('categories.id, categories.slug, categories.name')
            ->join('product_category_map', 'product_category_map.category_id = categories.id', 'inner')
            ->where('product_category_map.product_id', $productId)
            ->orderBy('categories.name', 'ASC')
            ->get()
            ->getResultArray();
    }

    public function tagsForProduct(int $productId): array
    {
        return db()->table('tags')
            ->select('tags.id, tags.slug, tags.name')
            ->join('product_tag_map', 'product_tag_map.tag_id = tags.id', 'inner')
            ->where('product_tag_map.product_id', $productId)
            ->orderBy('tags.name', 'ASC')
            ->get()
            ->getResultArray();
    }

    // ------------------------------------------------------------------
    // Kind helpers
    // ------------------------------------------------------------------

    private function modelFor(TaxonomyType $type): CategoriesModel|TagsModel
    {
        return $type === TaxonomyType::CATEGORY ? $this->categories : $this->tags;
    }

    private function tableFor(TaxonomyType $type): \CodeIgniter\Database\BaseBuilder
    {
        return $this->modelFor($type)->builder();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(TaxonomyType $type, array $row): Category|Tag
    {
        return $type === TaxonomyType::CATEGORY ? Category::fromRow($row) : Tag::fromRow($row);
    }
}
