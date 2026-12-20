<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure;

use CodeIgniter\Database\MigrationRunner;
use Config\Database;
use Config\Migrations;
use Modules\Catalog\Infrastructure\Repositories\CollectionRepository;
use Modules\Catalog\Infrastructure\Repositories\DatabaseRelatedProductRead;
use Modules\Catalog\Infrastructure\Repositories\FontFamilyRepository;
use Modules\Catalog\Infrastructure\Repositories\FontMetadataRepository;
use Modules\Catalog\Infrastructure\Repositories\FontStyleRepository;
use Modules\Catalog\Infrastructure\Repositories\ProductLicenseOptionRepository;
use Modules\Catalog\Infrastructure\Repositories\ProductRepository;
use Modules\Catalog\Infrastructure\Repositories\ProductVersionRepository;
use Modules\Catalog\Infrastructure\Repositories\TaxonomyRepository;

/**
 * Module database provider (test/dev seam; mirrors Creator/License).
 *
 * Production schema management is `php spark migrate --all` (README quick
 * start; PLAN.md §3 fixed filename ordering: 2026-12-18-0200 catalog
 * tables, 2026-12-18-0220 product_license_options). This provider exists
 * so the test lanes can stage ONLY the Catalog migration set without
 * depending on other modules' branches.
 *
 * @covers CAT-001 CAT-002 CAT-003 CAT-004 CAT-007 CAT-008 CAT-009
 */
final class DatabaseProvider
{
    public const MIGRATION_NAMESPACE = 'Modules\Catalog';

    /**
     * Run the Catalog module migrations (filename order) on the default
     * connection (tests group under ENVIRONMENT=testing). Idempotent.
     */
    public static function migrate(): void
    {
        $runner = self::runner();
        $runner->setNamespace(self::MIGRATION_NAMESPACE);
        $runner->latest('tests');
    }

    /**
     * Roll the Catalog module migrations back to version 0 (test cleanup).
     */
    public static function regress(): void
    {
        $runner = self::runner();
        $runner->setNamespace(self::MIGRATION_NAMESPACE);
        $runner->regress(0, 'tests');
    }

    // ------------------------------------------------------------------
    // Repository factories (module-local convenience for Config\Services)
    // ------------------------------------------------------------------

    public static function productRepository(): ProductRepository
    {
        return new ProductRepository(new \Modules\Catalog\Infrastructure\Models\ProductsModel());
    }

    public static function fontFamilyRepository(): FontFamilyRepository
    {
        return new FontFamilyRepository(new \Modules\Catalog\Infrastructure\Models\FontFamiliesModel());
    }

    public static function fontStyleRepository(): FontStyleRepository
    {
        return new FontStyleRepository(new \Modules\Catalog\Infrastructure\Models\FontStylesModel());
    }

    public static function fontMetadataRepository(): FontMetadataRepository
    {
        return new FontMetadataRepository(new \Modules\Catalog\Infrastructure\Models\FontMetadataModel());
    }

    public static function taxonomyRepository(): TaxonomyRepository
    {
        return new TaxonomyRepository(
            new \Modules\Catalog\Infrastructure\Models\CategoriesModel(),
            new \Modules\Catalog\Infrastructure\Models\TagsModel(),
        );
    }

    public static function productVersionRepository(): ProductVersionRepository
    {
        return new ProductVersionRepository(
            new \Modules\Catalog\Infrastructure\Models\ProductVersionsModel(),
            service('clock'),
        );
    }

    public static function productLicenseOptionRepository(): ProductLicenseOptionRepository
    {
        return new ProductLicenseOptionRepository(new \Modules\Catalog\Infrastructure\Models\ProductLicenseOptionsModel());
    }

    public static function collectionRepository(): CollectionRepository
    {
        return new CollectionRepository(new \Modules\Catalog\Infrastructure\Models\CollectionsModel());
    }

    public static function relatedProductRead(): DatabaseRelatedProductRead
    {
        return new DatabaseRelatedProductRead();
    }

    private static function runner(): MigrationRunner
    {
        $config          = new Migrations();
        $config->enabled = true;

        /** @var MigrationRunner $runner */
        $runner = service('migrations', $config, Database::connect(), false);

        return $runner;
    }
}
