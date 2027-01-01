<?php

declare(strict_types=1);

namespace Tests\Support\Catalog;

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
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;

/**
 * Feature-test factory: wires Catalog commands with REAL repositories on
 * the staged SQLite group plus the test doubles (SpyOutbox/SpyAuditWriter/
 * FixedClock/StubLicenseOptionQuery), mirroring how Creator feature tests
 * construct their use cases directly.
 */
final class CatalogCommandsFactory
{
    public static function createProduct(SpyAuditWriter $audit): CreateProduct
    {
        return new CreateProduct(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontFamilyRepository(),
            self::recordVersion(),
            $audit,
        );
    }

    public static function updateProduct(SpyAuditWriter $audit): UpdateProduct
    {
        return new UpdateProduct(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontFamilyRepository(),
            self::recordVersion(),
            $audit,
        );
    }

    public static function assignProductTaxonomy(SpyAuditWriter $audit): AssignProductTaxonomy
    {
        return new AssignProductTaxonomy(
            DatabaseProvider::productRepository(),
            DatabaseProvider::taxonomyRepository(),
            self::recordVersion(),
            $audit,
        );
    }

    public static function submitProductForReview(SpyOutbox $outbox, SpyAuditWriter $audit): SubmitProductForReview
    {
        return new SubmitProductForReview(
            DatabaseProvider::productRepository(),
            self::recordVersion(),
            $outbox,
            $audit,
        );
    }

    public static function pickUpProductForReview(SpyAuditWriter $audit): PickUpProductForReview
    {
        return new PickUpProductForReview(
            DatabaseProvider::productRepository(),
            self::recordVersion(),
            $audit,
        );
    }

    public static function decideProduct(SpyOutbox $outbox, SpyAuditWriter $audit): DecideProduct
    {
        return new DecideProduct(
            DatabaseProvider::productRepository(),
            self::recordVersion(),
            $outbox,
            $audit,
        );
    }

    public static function publishProduct(SpyOutbox $outbox, SpyAuditWriter $audit): PublishProduct
    {
        return new PublishProduct(
            DatabaseProvider::productRepository(),
            self::recordVersion(),
            $outbox,
            $audit,
            new FixedClock(),
        );
    }

    public static function suspendProduct(SpyOutbox $outbox, SpyAuditWriter $audit): SuspendProduct
    {
        return new SuspendProduct(
            DatabaseProvider::productRepository(),
            self::recordVersion(),
            $outbox,
            $audit,
        );
    }

    public static function resolveSuspension(SpyOutbox $outbox, SpyAuditWriter $audit): ResolveSuspension
    {
        return new ResolveSuspension(
            DatabaseProvider::productRepository(),
            self::recordVersion(),
            $outbox,
            $audit,
        );
    }

    public static function archiveProduct(SpyOutbox $outbox, SpyAuditWriter $audit): ArchiveProduct
    {
        return new ArchiveProduct(
            DatabaseProvider::productRepository(),
            self::recordVersion(),
            $outbox,
            $audit,
            new FixedClock(),
        );
    }

    public static function addFontStyle(SpyAuditWriter $audit): AddFontStyle
    {
        return new AddFontStyle(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontStyleRepository(),
            self::recordVersion(),
            $audit,
        );
    }

    public static function reorderFontStyles(SpyAuditWriter $audit): ReorderFontStyles
    {
        return new ReorderFontStyles(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontStyleRepository(),
            self::recordVersion(),
            $audit,
        );
    }

    public static function removeFontStyle(SpyAuditWriter $audit): RemoveFontStyle
    {
        return new RemoveFontStyle(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontStyleRepository(),
            self::recordVersion(),
            $audit,
        );
    }

    public static function saveFontMetadata(SpyAuditWriter $audit): SaveFontMetadata
    {
        return new SaveFontMetadata(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontMetadataRepository(),
            self::recordVersion(),
            $audit,
        );
    }

    public static function setProductPricing(
        LicenseOptionQueryInterface $licenseQuery,
        SpyAuditWriter $audit,
    ): SetProductPricing {
        return new SetProductPricing(
            DatabaseProvider::productRepository(),
            DatabaseProvider::productLicenseOptionRepository(),
            $licenseQuery,
            self::recordVersion(),
            $audit,
        );
    }

    public static function createTaxonomyValue(SpyAuditWriter $audit): CreateTaxonomyValue
    {
        return new CreateTaxonomyValue(
            DatabaseProvider::taxonomyRepository(),
            $audit,
        );
    }

    public static function updateTaxonomyValue(SpyAuditWriter $audit): UpdateTaxonomyValue
    {
        return new UpdateTaxonomyValue(
            DatabaseProvider::taxonomyRepository(),
            $audit,
        );
    }

    // ------------------------------------------------------------------
    // CAT-009 collection curation
    // ------------------------------------------------------------------

    public static function createCollection(SpyAuditWriter $audit): CreateCollection
    {
        return new CreateCollection(
            DatabaseProvider::collectionRepository(),
            $audit,
        );
    }

    public static function updateCollection(SpyAuditWriter $audit): UpdateCollection
    {
        return new UpdateCollection(
            DatabaseProvider::collectionRepository(),
            $audit,
        );
    }

    public static function deleteCollection(SpyAuditWriter $audit): DeleteCollection
    {
        return new DeleteCollection(
            DatabaseProvider::collectionRepository(),
            $audit,
        );
    }

    public static function attachProductToCollection(SpyAuditWriter $audit): AttachProductToCollection
    {
        return new AttachProductToCollection(
            DatabaseProvider::collectionRepository(),
            DatabaseProvider::productRepository(),
            $audit,
        );
    }

    public static function detachProductFromCollection(SpyAuditWriter $audit): DetachProductFromCollection
    {
        return new DetachProductFromCollection(
            DatabaseProvider::collectionRepository(),
            $audit,
        );
    }

    public static function recordVersion(): RecordProductVersion
    {
        return new RecordProductVersion(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontFamilyRepository(),
            DatabaseProvider::fontStyleRepository(),
            DatabaseProvider::fontMetadataRepository(),
            DatabaseProvider::taxonomyRepository(),
            DatabaseProvider::productLicenseOptionRepository(),
            DatabaseProvider::productVersionRepository(),
            new FixedClock(),
        );
    }
}
