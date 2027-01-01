<?php

declare(strict_types=1);

namespace Modules\Catalog\Config;

use Modules\Catalog\Application\Commands\AddFontStyle;
use Modules\Catalog\Application\Commands\ArchiveProduct;
use Modules\Catalog\Application\Commands\AssignProductTaxonomy;
use Modules\Catalog\Application\Commands\AttachProductToCollection;
use Modules\Catalog\Application\Commands\CreateCollection;
use Modules\Catalog\Application\Commands\CreateProduct;
use Modules\Catalog\Application\Commands\CreateTaxonomyValue;
use Modules\Catalog\Application\Commands\DecideProduct;
use Modules\Catalog\Application\Commands\DeleteCollection;
use Modules\Catalog\Application\Commands\DetachProductFromCollection;
use Modules\Catalog\Application\Commands\PickUpProductForReview;
use Modules\Catalog\Application\Commands\PublishProduct;
use Modules\Catalog\Application\Commands\RecordProductVersion;
use Modules\Catalog\Application\Commands\RemoveFontStyle;
use Modules\Catalog\Application\Commands\ReorderFontStyles;
use Modules\Catalog\Application\Commands\ResolveSuspension;
use Modules\Catalog\Application\Commands\SaveFontMetadata;
use Modules\Catalog\Application\Commands\SetProductPricing;
use Modules\Catalog\Application\Commands\SubmitProductForReview;
use Modules\Catalog\Application\Commands\SuspendProduct;
use Modules\Catalog\Application\Commands\UpdateCollection;
use Modules\Catalog\Application\Commands\UpdateProduct;
use Modules\Catalog\Application\Commands\UpdateTaxonomyValue;
use Modules\Catalog\Application\Contracts\ModerationQueueQueryInterface;
use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Catalog\Application\Contracts\PublishedProductQueryInterface;
use Modules\Catalog\Application\Queries\CollectionsQuery;
use Modules\Catalog\Application\Queries\CreatorProductsQuery;
use Modules\Catalog\Application\Queries\ModerationQueueQuery;
use Modules\Catalog\Application\Queries\ProductPricingQuery;
use Modules\Catalog\Application\Queries\ProductVersionsQuery;
use Modules\Catalog\Application\Queries\PublicCatalogQuery;
use Modules\Catalog\Application\Queries\TaxonomyQuery;
use Modules\Catalog\Domain\Contracts\CollectionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\FontFamilyRepositoryInterface;
use Modules\Catalog\Domain\Contracts\FontMetadataRepositoryInterface;
use Modules\Catalog\Domain\Contracts\FontStyleRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductVersionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\RelatedProductReadInterface;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;

/**
 * Catalog module service registry (module-local, BaseService-style).
 *
 * register() is invoked once at pre_system by app/Config/Services::
 * registerModules(). The Catalog module has NO inbound domain-event
 * subscriptions in this branch (future Search subscribes to
 * catalog.product_published — Search module lands later), so register()
 * only (re)asserts repository bindings — no dispatcher side effects, no
 * outbox/audit rebinding (those are cross-module contracts owned by
 * Notification/Admin).
 *
 * Cross-module CONSUMED seam: the License module query
 * (Modules\License\Config\Services::licenseOptionQuery(), frozen
 * LicenseOptionQueryInterface) is resolved once here and injected into the
 * commands/queries that validate license template ids (PRD §8.3).
 *
 * Services resolve lazily (factories, shared by default) and are reachable
 * via `service('productRepository')` etc. (Config\Modules 'services' alias
 * auto-discovers module Config\Services classes) or directly through
 * Modules\Catalog\Config\Services::xxx().
 *
 * @covers CAT-001 CAT-002 CAT-003 CAT-004 CAT-005 CAT-006 CAT-007 CAT-008 CAT-009
 */
final class Services
{
    /**
     * Local repository bindings (interface => concrete). Tests may swap
     * bindings before resolving services (test seam, mirrors Creator).
     *
     * @var array<class-string, class-string>
     */
    private static array $bindings = [
        ProductRepositoryInterface::class           => \Modules\Catalog\Infrastructure\Repositories\ProductRepository::class,
        FontFamilyRepositoryInterface::class        => \Modules\Catalog\Infrastructure\Repositories\FontFamilyRepository::class,
        FontStyleRepositoryInterface::class         => \Modules\Catalog\Infrastructure\Repositories\FontStyleRepository::class,
        FontMetadataRepositoryInterface::class     => \Modules\Catalog\Infrastructure\Repositories\FontMetadataRepository::class,
        TaxonomyRepositoryInterface::class          => \Modules\Catalog\Infrastructure\Repositories\TaxonomyRepository::class,
        ProductVersionRepositoryInterface::class   => \Modules\Catalog\Infrastructure\Repositories\ProductVersionRepository::class,
        ProductLicenseOptionRepositoryInterface::class => \Modules\Catalog\Infrastructure\Repositories\ProductLicenseOptionRepository::class,
        CollectionRepositoryInterface::class       => \Modules\Catalog\Infrastructure\Repositories\CollectionRepository::class,
        RelatedProductReadInterface::class         => \Modules\Catalog\Infrastructure\Repositories\DatabaseRelatedProductRead::class,
    ];

    /**
     * Shared instances keyed by factory method name.
     *
     * @var array<string, object>
     */
    private static array $instances = [];

    /**
     * Module registration entry point (app/Config/Services::
     * registerModules()). Catalog only EMITS product lifecycle events in
     * this branch (ProductSubmittedForReview / ProductApproved /
     * ProductPublished through the OutboxInterface); no inbound
     * subscriptions exist yet — nothing is registered on the dispatcher.
     */
    public static function register(): void
    {
        self::$bindings = [
            ProductRepositoryInterface::class           => \Modules\Catalog\Infrastructure\Repositories\ProductRepository::class,
            FontFamilyRepositoryInterface::class        => \Modules\Catalog\Infrastructure\Repositories\FontFamilyRepository::class,
            FontStyleRepositoryInterface::class         => \Modules\Catalog\Infrastructure\Repositories\FontStyleRepository::class,
            FontMetadataRepositoryInterface::class     => \Modules\Catalog\Infrastructure\Repositories\FontMetadataRepository::class,
            TaxonomyRepositoryInterface::class          => \Modules\Catalog\Infrastructure\Repositories\TaxonomyRepository::class,
            ProductVersionRepositoryInterface::class   => \Modules\Catalog\Infrastructure\Repositories\ProductVersionRepository::class,
            ProductLicenseOptionRepositoryInterface::class => \Modules\Catalog\Infrastructure\Repositories\ProductLicenseOptionRepository::class,
            CollectionRepositoryInterface::class       => \Modules\Catalog\Infrastructure\Repositories\CollectionRepository::class,
            RelatedProductReadInterface::class         => \Modules\Catalog\Infrastructure\Repositories\DatabaseRelatedProductRead::class,
        ];
    }

    /**
     * Swap a repository binding (test seam).
     */
    public static function bind(string $interface, string $concrete): void
    {
        self::$bindings[$interface] = $concrete;
    }

    /**
     * Clear shared instances (test seam; avoids cross-test leakage).
     */
    public static function reset(): void
    {
        self::$instances = [];
    }

    // ------------------------------------------------------------------
    // Repositories
    // ------------------------------------------------------------------

    public static function productRepository(bool $getShared = true): ProductRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ProductRepositoryInterface {
            $class = self::$bindings[ProductRepositoryInterface::class];

            return new $class(new \Modules\Catalog\Infrastructure\Models\ProductsModel());
        });
    }

    public static function fontFamilyRepository(bool $getShared = true): FontFamilyRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): FontFamilyRepositoryInterface {
            $class = self::$bindings[FontFamilyRepositoryInterface::class];

            return new $class(new \Modules\Catalog\Infrastructure\Models\FontFamiliesModel());
        });
    }

    public static function fontStyleRepository(bool $getShared = true): FontStyleRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): FontStyleRepositoryInterface {
            $class = self::$bindings[FontStyleRepositoryInterface::class];

            return new $class(new \Modules\Catalog\Infrastructure\Models\FontStylesModel());
        });
    }

    public static function fontMetadataRepository(bool $getShared = true): FontMetadataRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): FontMetadataRepositoryInterface {
            $class = self::$bindings[FontMetadataRepositoryInterface::class];

            return new $class(new \Modules\Catalog\Infrastructure\Models\FontMetadataModel());
        });
    }

    public static function taxonomyRepository(bool $getShared = true): TaxonomyRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): TaxonomyRepositoryInterface {
            $class = self::$bindings[TaxonomyRepositoryInterface::class];

            return new $class(
                new \Modules\Catalog\Infrastructure\Models\CategoriesModel(),
                new \Modules\Catalog\Infrastructure\Models\TagsModel(),
            );
        });
    }

    public static function productVersionRepository(bool $getShared = true): ProductVersionRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ProductVersionRepositoryInterface {
            $class = self::$bindings[ProductVersionRepositoryInterface::class];

            return new $class(
                new \Modules\Catalog\Infrastructure\Models\ProductVersionsModel(),
                service('clock'),
            );
        });
    }

    public static function productLicenseOptionRepository(bool $getShared = true): ProductLicenseOptionRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ProductLicenseOptionRepositoryInterface {
            $class = self::$bindings[ProductLicenseOptionRepositoryInterface::class];

            return new $class(new \Modules\Catalog\Infrastructure\Models\ProductLicenseOptionsModel());
        });
    }

    public static function collectionRepository(bool $getShared = true): CollectionRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CollectionRepositoryInterface {
            $class = self::$bindings[CollectionRepositoryInterface::class];

            return new $class(new \Modules\Catalog\Infrastructure\Models\CollectionsModel());
        });
    }

    public static function relatedProductRead(bool $getShared = true): RelatedProductReadInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): RelatedProductReadInterface {
            $class = self::$bindings[RelatedProductReadInterface::class];

            return new $class();
        });
    }

    // ------------------------------------------------------------------
    // Cross-module seam (License) — frozen LicenseOptionQueryInterface
    // ------------------------------------------------------------------

    public static function licenseOptionQuery(bool $getShared = true): LicenseOptionQueryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): LicenseOptionQueryInterface {
            // Consumed seam: the License module owns the implementation.
            return \Modules\License\Config\Services::licenseOptionQuery();
        });
    }

    // ------------------------------------------------------------------
    // Shared command support
    // ------------------------------------------------------------------

    public static function recordProductVersion(bool $getShared = true): RecordProductVersion
    {
        return self::shared(__FUNCTION__, $getShared, static function (): RecordProductVersion {
            return new RecordProductVersion(
                self::productRepository(),
                self::fontFamilyRepository(),
                self::fontStyleRepository(),
                self::fontMetadataRepository(),
                self::taxonomyRepository(),
                self::productLicenseOptionRepository(),
                self::productVersionRepository(),
                service('clock'),
            );
        });
    }

    // ------------------------------------------------------------------
    // Queries (cross-module contracts + module-internal read services)
    // ------------------------------------------------------------------

    public static function publicCatalogQuery(bool $getShared = true): PublishedProductQueryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): PublishedProductQueryInterface {
            return new PublicCatalogQuery(
                self::productRepository(),
                self::fontStyleRepository(),
                self::fontMetadataRepository(),
                self::taxonomyRepository(),
                self::productLicenseOptionRepository(),
                self::licenseOptionQuery(),
                self::relatedProductRead(),
            );
        });
    }

    public static function collectionsQuery(bool $getShared = true): CollectionsQuery
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CollectionsQuery {
            return new CollectionsQuery(
                self::collectionRepository(),
            );
        });
    }

    public static function productPricingQuery(bool $getShared = true): ProductPricingQueryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ProductPricingQueryInterface {
            return new ProductPricingQuery(
                self::productLicenseOptionRepository(),
                self::productRepository(),
            );
        });
    }

    public static function moderationQueueQuery(bool $getShared = true): ModerationQueueQueryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ModerationQueueQueryInterface {
            return new ModerationQueueQuery(
                self::productRepository(),
            );
        });
    }

    public static function creatorProductsQuery(bool $getShared = true): CreatorProductsQuery
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreatorProductsQuery {
            return new CreatorProductsQuery(
                self::productRepository(),
                self::fontFamilyRepository(),
                self::fontStyleRepository(),
                self::fontMetadataRepository(),
                self::taxonomyRepository(),
                self::productLicenseOptionRepository(),
                self::licenseOptionQuery(),
            );
        });
    }

    public static function productVersionsQuery(bool $getShared = true): ProductVersionsQuery
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ProductVersionsQuery {
            return new ProductVersionsQuery(
                self::productVersionRepository(),
            );
        });
    }

    public static function taxonomyQuery(bool $getShared = true): TaxonomyQuery
    {
        return self::shared(__FUNCTION__, $getShared, static function (): TaxonomyQuery {
            return new TaxonomyQuery(
                self::taxonomyRepository(),
            );
        });
    }

    // ------------------------------------------------------------------
    // Commands (use cases)
    // ------------------------------------------------------------------

    public static function createProduct(bool $getShared = true): CreateProduct
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreateProduct {
            return new CreateProduct(
                self::productRepository(),
                self::fontFamilyRepository(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function updateProduct(bool $getShared = true): UpdateProduct
    {
        return self::shared(__FUNCTION__, $getShared, static function (): UpdateProduct {
            return new UpdateProduct(
                self::productRepository(),
                self::fontFamilyRepository(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function assignProductTaxonomy(bool $getShared = true): AssignProductTaxonomy
    {
        return self::shared(__FUNCTION__, $getShared, static function (): AssignProductTaxonomy {
            return new AssignProductTaxonomy(
                self::productRepository(),
                self::taxonomyRepository(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function submitProductForReview(bool $getShared = true): SubmitProductForReview
    {
        return self::shared(__FUNCTION__, $getShared, static function (): SubmitProductForReview {
            return new SubmitProductForReview(
                self::productRepository(),
                self::recordProductVersion(),
                service('outbox'),
                service('auditWriter'),
            );
        });
    }

    public static function decideProduct(bool $getShared = true): DecideProduct
    {
        return self::shared(__FUNCTION__, $getShared, static function (): DecideProduct {
            return new DecideProduct(
                self::productRepository(),
                self::recordProductVersion(),
                service('outbox'),
                service('auditWriter'),
            );
        });
    }

    public static function pickUpProductForReview(bool $getShared = true): PickUpProductForReview
    {
        return self::shared(__FUNCTION__, $getShared, static function (): PickUpProductForReview {
            return new PickUpProductForReview(
                self::productRepository(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function publishProduct(bool $getShared = true): PublishProduct
    {
        return self::shared(__FUNCTION__, $getShared, static function (): PublishProduct {
            return new PublishProduct(
                self::productRepository(),
                self::recordProductVersion(),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
            );
        });
    }

    public static function suspendProduct(bool $getShared = true): SuspendProduct
    {
        return self::shared(__FUNCTION__, $getShared, static function (): SuspendProduct {
            return new SuspendProduct(
                self::productRepository(),
                self::recordProductVersion(),
                service('outbox'),
                service('auditWriter'),
            );
        });
    }

    public static function resolveSuspension(bool $getShared = true): ResolveSuspension
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ResolveSuspension {
            return new ResolveSuspension(
                self::productRepository(),
                self::recordProductVersion(),
                service('outbox'),
                service('auditWriter'),
            );
        });
    }

    public static function archiveProduct(bool $getShared = true): ArchiveProduct
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ArchiveProduct {
            return new ArchiveProduct(
                self::productRepository(),
                self::recordProductVersion(),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
            );
        });
    }

    public static function addFontStyle(bool $getShared = true): AddFontStyle
    {
        return self::shared(__FUNCTION__, $getShared, static function (): AddFontStyle {
            return new AddFontStyle(
                self::productRepository(),
                self::fontStyleRepository(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function reorderFontStyles(bool $getShared = true): ReorderFontStyles
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ReorderFontStyles {
            return new ReorderFontStyles(
                self::productRepository(),
                self::fontStyleRepository(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function removeFontStyle(bool $getShared = true): RemoveFontStyle
    {
        return self::shared(__FUNCTION__, $getShared, static function (): RemoveFontStyle {
            return new RemoveFontStyle(
                self::productRepository(),
                self::fontStyleRepository(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function saveFontMetadata(bool $getShared = true): SaveFontMetadata
    {
        return self::shared(__FUNCTION__, $getShared, static function (): SaveFontMetadata {
            return new SaveFontMetadata(
                self::productRepository(),
                self::fontMetadataRepository(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function setProductPricing(bool $getShared = true): SetProductPricing
    {
        return self::shared(__FUNCTION__, $getShared, static function (): SetProductPricing {
            return new SetProductPricing(
                self::productRepository(),
                self::productLicenseOptionRepository(),
                self::licenseOptionQuery(),
                self::recordProductVersion(),
                service('auditWriter'),
            );
        });
    }

    public static function createTaxonomyValue(bool $getShared = true): CreateTaxonomyValue
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreateTaxonomyValue {
            return new CreateTaxonomyValue(
                self::taxonomyRepository(),
                service('auditWriter'),
            );
        });
    }

    public static function createCollection(bool $getShared = true): CreateCollection
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreateCollection {
            return new CreateCollection(
                self::collectionRepository(),
                service('auditWriter'),
            );
        });
    }

    public static function updateCollection(bool $getShared = true): UpdateCollection
    {
        return self::shared(__FUNCTION__, $getShared, static function (): UpdateCollection {
            return new UpdateCollection(
                self::collectionRepository(),
                service('auditWriter'),
            );
        });
    }

    public static function deleteCollection(bool $getShared = true): DeleteCollection
    {
        return self::shared(__FUNCTION__, $getShared, static function (): DeleteCollection {
            return new DeleteCollection(
                self::collectionRepository(),
                service('auditWriter'),
            );
        });
    }

    public static function attachProductToCollection(bool $getShared = true): AttachProductToCollection
    {
        return self::shared(__FUNCTION__, $getShared, static function (): AttachProductToCollection {
            return new AttachProductToCollection(
                self::collectionRepository(),
                self::productRepository(),
                service('auditWriter'),
            );
        });
    }

    public static function detachProductFromCollection(bool $getShared = true): DetachProductFromCollection
    {
        return self::shared(__FUNCTION__, $getShared, static function (): DetachProductFromCollection {
            return new DetachProductFromCollection(
                self::collectionRepository(),
                service('auditWriter'),
            );
        });
    }

    public static function updateTaxonomyValue(bool $getShared = true): UpdateTaxonomyValue
    {
        return self::shared(__FUNCTION__, $getShared, static function (): UpdateTaxonomyValue {
            return new UpdateTaxonomyValue(
                self::taxonomyRepository(),
                service('auditWriter'),
            );
        });
    }

    // ------------------------------------------------------------------

    /**
     * @template T of object
     *
     * @param callable(): T $factory
     *
     * @return T
     */
    private static function shared(string $key, bool $getShared, callable $factory): object
    {
        if (! $getShared) {
            return $factory();
        }

        return self::$instances[$key] ??= $factory();
    }
}
