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
use Modules\Catalog\Domain\Contracts\CollectionRepositoryInterface;
use Modules\Catalog\Domain\Entities\Collection;
use Modules\Catalog\Domain\Exceptions\InvalidCollection;

/**
 * Create a platform-curated collection (CAT-009; CATALOG_COLLECTIONS_MANAGE
 * per docs/permission-matrix.md — moderator/admin).
 *
 * Slug uniqueness is global across collections (one public URL namespace).
 *
 * @covers CAT-009
 */
final class CreateCollection
{
    public function __construct(
        private readonly CollectionRepositoryInterface $collections,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing CATALOG_COLLECTIONS_MANAGE
     * @throws InvalidCollection          slug already used
     * @throws \InvalidArgumentException   invalid title/slug
     *
     * @return int created collection id
     */
    public function handle(ActorContext $actor, string $title, string $slug, ?string $description = null, bool $isVisible = true): int
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CATALOG_COLLECTIONS_MANAGE);

        if ($this->collections->slugExists($slug)) {
            throw InvalidCollection::slugTaken($slug);
        }

        $collection = Collection::draft(title: $title, slug: $slug, description: $description, isVisible: $isVisible);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $id = AtomicTransaction::run(
            'collections#' . $slug,
            function () use ($collection, $title, $slug, $isVisible, $actor) {
            $id = $this->collections->insert($collection);

            $this->audit->record(
                'catalog.collection_created',
                'collection',
                $id,
                [
                    'title'          => $title,
                    'slug'           => $slug,
                    'is_visible'     => $isVisible,
                    'correlation_id' => $actor->correlationId,
                ],
            );


            return $id;
            },
        );

            // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_COLLECTIONS);


        return $id;
    }
}
