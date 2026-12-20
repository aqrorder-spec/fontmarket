<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Contracts\AuditWriterInterface;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Domain\Entities\Category;
use Modules\Catalog\Domain\Entities\Tag;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Catalog\Domain\Exceptions\TaxonomyValueNotFound;

/**
 * Update a taxonomy value (CAT-003: admin may rename a category/tag or
 * deactivate it; rows are never deleted — product mappings keep their
 * targets, and inactive values stop appearing in filters/assignments).
 *
 * @covers CAT-003
 */
final class UpdateTaxonomyValue
{
    public function __construct(
        private readonly TaxonomyRepositoryInterface $taxonomy,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing CATALOG_TAXONOMY_MANAGE
     * @throws TaxonomyValueNotFound        unknown category/tag id
     * @throws \InvalidArgumentException   invalid name
     */
    public function handle(ActorContext $actor, TaxonomyType $type, int $id, string $name, bool $isActive): void
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CATALOG_TAXONOMY_MANAGE);

        $value = $this->taxonomy->findById($type, $id);

        if ($value === null) {
            throw TaxonomyValueNotFound::forId($type, $id);
        }

        $updated = $value instanceof Category
            ? $value->withDetails($name, $isActive)
            : ($value instanceof Tag ? $value->withDetails($name, $isActive) : null);

        if ($updated === null) {
            throw TaxonomyValueNotFound::forId($type, $id);
        }

        $db = db_connect();
        $db->transBegin();

        try {
            $this->taxonomy->update($type, $updated);

            $this->audit->record(
                'catalog.taxonomy_updated',
                $type->label(),
                $id,
                [
                    'name'          => $name,
                    'is_active'     => $isActive,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            $db->transCommit();

            // Phase-6 cache-aside: bump the namespaces version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_TAXONOMY, CacheNamespaces::CATALOG_PRODUCTS);
        } catch (\Throwable $exception) {
            $db->transRollback();
            throw $exception;
        }
    }
}
