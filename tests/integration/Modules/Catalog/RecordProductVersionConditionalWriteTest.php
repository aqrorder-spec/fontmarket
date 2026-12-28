<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use Modules\Catalog\Application\Commands\RecordProductVersion;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * PM3-REM-01 (PM-AUD-03 finding PM3-CAT-01, 2026-12-28): every product
 * write funnels through RecordProductVersion::recordChange — a full-row
 * UPDATE by primary key with NO status/version predicate and the verdict
 * discarded. Two writers that read version N both wrote N+1; the loser's
 * UPDATE landed and only its product_versions INSERT died on
 * UNIQUE(product_id, version) — an ACCIDENTAL optimistic lock answering a
 * raw DatabaseException. The lock is now explicit: the UPDATE carries
 * `WHERE id AND version = <the read version>` and the false verdict is the
 * typed InvalidProductState (the controllers already map it).
 *
 * @covers PM3-CAT-01
 */
final class RecordProductVersionConditionalWriteTest extends TestCase
{
    use DatabaseTestTrait;

    protected $namespace = 'Modules\Catalog';

    private RecordProductVersion $versions;

    protected function setUp(): void
    {
        parent::setUp();

        // stageAll: recordChange snapshots the family's styles/metadata/taxonomy.
        CatalogTestDatabase::stageAll([7]);

        $this->versions = CatalogCommandsFactory::recordVersion();
    }

    public function testTheSecondWriterOnAStaleVersionIsRefusedTypedAndWritesNothing(): void
    {
        $familyId  = CatalogTestDatabase::family();
        $productId = CatalogTestDatabase::product(7, $familyId, 'stale-version-race', 'draft');
        $products  = DatabaseProvider::productRepository();

        // Two readers of the SAME committed version.
        $readerA = $products->findById($productId);
        $readerB = $products->findById($productId);

        $this->assertNotNull($readerA);
        $this->assertNotNull($readerB);
        $this->assertSame($readerA->version, $readerB->version);

        $db = db();
        $db->transBegin();
        $first = $this->versions->recordChange($readerA->withStatus(ProductStatus::SUBMITTED), 'first writer', null, 7);
        $db->transCommit();

        $db->transBegin();
        $refused = null;

        try {
            $this->versions->recordChange($readerB->withStatus(ProductStatus::ARCHIVED), 'second writer (stale)', null, 7);
        } catch (InvalidProductState $typed) {
            $refused = $typed;
        } finally {
            $db->transRollback();
        }

        $this->assertNotNull($refused, 'The stale write must answer the TYPED refusal, never a raw unique-key death.');
        $this->assertSame('submitted', DatabaseProvider::productRepository()->findById($productId)?->statusValue());
        $this->assertSame($first->version, DatabaseProvider::productRepository()->findById($productId)?->version);
        $this->assertSame(1, (int) db()->table('product_versions')->where('product_id', $productId)->countAllResults(), 'Only the first writer appends a version row.');
    }

    public function testTheRepositoryVerdictIsFalseForAStaleExpectedVersion(): void
    {
        $familyId  = CatalogTestDatabase::family();
        $productId = CatalogTestDatabase::product(7, $familyId, 'stale-verdict', 'draft');
        $products  = DatabaseProvider::productRepository();

        $current = $products->findById($productId);
        $this->assertNotNull($current);

        $next = $current->withNextVersion();

        $this->assertTrue($products->update($next, $current->version), 'The current version matches: the write lands.');
        $this->assertFalse($products->update($next->withNextVersion(), $current->version), 'A stale expected version moves nothing.');
        $this->assertSame($next->version, $products->findById($productId)?->version);
    }
}
