<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Tx\AtomicTransaction;
use Common\Cache\CacheNamespaces;
use Common\Contracts\AuditWriterInterface;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Domain\Entities\Category;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Catalog\Domain\Exceptions\InvalidTaxonomyValue;

/**
 * Create a taxonomy value — category or tag (CAT-003: taxonomy managed by
 * admins through CATALOG_TAXONOMY_MANAGE per docs/permission-matrix.md).
 *
 * Slug uniqueness is enforced per kind (category/tag slugs are independent
 * namespaces, mirroring the two lookup tables).
 *
 * @covers CAT-003
 */
final class CreateTaxonomyValue
{
    public function __construct(
        private readonly TaxonomyRepositoryInterface $taxonomy,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing CATALOG_TAXONOMY_MANAGE
     * @throws InvalidTaxonomyValue        slug already used by this kind
     * @throws \InvalidArgumentException   invalid name/slug
     *
     * @return int created value id
     */
    public function handle(ActorContext $actor, TaxonomyType $type, string $name, string $slug, bool $isActive = true): int
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CATALOG_TAXONOMY_MANAGE);

        if ($this->taxonomy->slugExists($type, $slug)) {
            throw InvalidTaxonomyValue::slugTaken($type, $slug);
        }

        $value = Category::draft(name: $name, slug: $slug, isActive: $isActive);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $id = AtomicTransaction::run(
            'taxonomy#' . $slug,
            function () use ($type, $value, $name, $slug, $isActive, $actor) {
            $id = $this->taxonomy->insert($type, $value);

            $this->audit->record(
                'catalog.taxonomy_created',
                $type->label(),
                $id,
                [
                    'name'          => $name,
                    'slug'          => $slug,
                    'is_active'     => $isActive,
                    'correlation_id' => $actor->correlationId,
                ],
            );


            return $id;
            },
        );

            // Phase-6 cache-aside: bump the namespaces version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_TAXONOMY, CacheNamespaces::CATALOG_PRODUCTS);


        return $id;
    }
}
