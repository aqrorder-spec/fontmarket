<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Pagination\PageRequest;
use Modules\Catalog\Application\Queries\ModerationQueueQuery;
use Modules\Catalog\Application\Queries\ProductPricingQuery;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Modules\License\Config\Services as LicenseServices;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * PM3-REM-01 (PM-AUD-03 finding PM3-COV-01, 2026-12-28): two real query
 * implementations had NO direct pin — ModerationQueueQuery was referenced by
 * no test at all (only the Admin dashboard's fake), and ProductPricingQuery's
 * real implementation was exercised only through HTTP add-to-cart. These
 * lanes pin both against the real SQLite schema. (The creator/admin HTTP
 * mapping lanes — 0 hits anywhere in tests/ — are the COV item carried
 * forward: they need a Shield session fixture.)
 *
 * @covers PM3-COV-01
 */
final class CatalogQueryPinsTest extends TestCase
{
    use DatabaseTestTrait;

    protected $namespace = 'Modules\Catalog';

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stageAll([7]);

        // The real pricing query resolves template names through the License
        // module's registry (the module registrar does this at pre_system).
        LicenseServices::register();
    }

    public function testTheModerationQueueListsOnlyTheQueueStatusesInQueueOrder(): void
    {
        $familyId = CatalogTestDatabase::family();

        $submitted   = CatalogTestDatabase::product(7, $familyId, 'queue-submitted', 'submitted');
        $underReview = CatalogTestDatabase::product(7, CatalogTestDatabase::family('Queue Family B'), 'queue-under-review', 'under_review');
        $suspended   = CatalogTestDatabase::product(7, CatalogTestDatabase::family('Queue Family C'), 'queue-suspended', 'suspended');
        CatalogTestDatabase::product(7, CatalogTestDatabase::family('Queue Family D'), 'queue-draft', 'draft');
        CatalogTestDatabase::product(7, CatalogTestDatabase::family('Queue Family E'), 'queue-published', 'published');
        CatalogTestDatabase::product(7, CatalogTestDatabase::family('Queue Family F'), 'queue-rejected', 'rejected');

        $page = (new ModerationQueueQuery(DatabaseProvider::productRepository()))
            ->listQueue(PageRequest::of(1, 50, 'updated'));

        $ids = array_map(static fn (object $row): int => (int) $row->id, $page->items);

        $this->assertSame([$submitted, $underReview, $suspended], $ids, 'Only submitted/under_review/suspended, oldest update first, id tiebreak.');
    }

    public function testProductPricingAnswersActiveOptionsOnlyAndNullForAnInactiveOption(): void
    {
        $familyId  = CatalogTestDatabase::family();
        $productId = CatalogTestDatabase::product(7, $familyId, 'pricing-pin', 'draft');
        CatalogTestDatabase::licenseTemplate(1);
        CatalogTestDatabase::licenseTemplate(2);

        $defaultOption  = CatalogTestDatabase::licenseOption($productId, 1, ['is_default' => 1, 'is_active' => 1]);
        $inactiveOption = CatalogTestDatabase::licenseOption($productId, 2, ['is_default' => 0, 'is_active' => 0]);

        $query    = new ProductPricingQuery(DatabaseProvider::productLicenseOptionRepository(), DatabaseProvider::productRepository());
        $options  = $query->activeOptionsForProduct($productId);
        $optionIds = array_map(static fn (object $option): int => $option->id, $options);

        $this->assertSame([$defaultOption], $optionIds, 'The active option alone; the inactive one never surfaces.');
        $this->assertNull($query->findActiveOption($productId, $inactiveOption), 'An inactive option answers null — the Cart/Checkout floor.');
        $this->assertNotNull($query->findActiveOption($productId, $defaultOption));
    }
}
