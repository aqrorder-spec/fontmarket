<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Pagination\PageRequest;
use Modules\Catalog\Domain\Entities\ProductVersion;
use Modules\Catalog\Infrastructure\Repositories\ProductVersionRepository;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\FixedClock;
use Tests\Support\TestCase;

/**
 * Product version repository (CAT-008: immutable history rows — record +
 * newest-first listing; the row shape carries status, snapshot, summary,
 * reason, actor, timestamp).
 *
 * @covers CAT-008
 */
final class ProductVersionRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private ProductVersionRepository $versions;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([7]);

        $this->versions = new ProductVersionRepository(
            new \Modules\Catalog\Infrastructure\Models\ProductVersionsModel(),
            new FixedClock(),
        );
    }

    public function testRecordStampsCreatedAtFromTheClock(): void
    {
        [$productId] = $this->stagedProduct('vers-clock');

        $this->versions->record(ProductVersion::record(
            $productId,
            1,
            'draft',
            '{"version": 1}',
            'product created (draft)',
            null,
            7,
        ));

        $row = db()->table('product_versions')->where('product_id', $productId)->get()->getRowArray();

        self::assertSame('2026-12-18 12:00:00', (string) $row['created_at'], 'Clock seam stamps the history row.');
        self::assertSame('product created (draft)', (string) $row['change_summary']);
        self::assertNull($row['reason']);
    }

    public function testListIsNewestFirstAndPaginated(): void
    {
        [$productId] = $this->stagedProduct('vers-order');

        foreach ([
            [1, 'draft', 'product created (draft)'],
            [2, 'submitted', 'submitted for review'],
            [3, 'under_review', 'picked up for review'],
            [4, 'approved', 'moderation decision: approved'],
            [5, 'published', 'published'],
        ] as [$version, $status, $summary]) {
            $this->versions->record(ProductVersion::record(
                $productId,
                $version,
                $status,
                sprintf('{"version": %d}', $version),
                $summary,
                $version >= 2 ? 'reason ' . $version : null,
                7,
            ));
        }

        $page = $this->versions->listByProduct($productId, PageRequest::of(1, 2, 'id'));

        self::assertSame(5, $page->total);
        self::assertCount(2, $page->items);

        $versionsListed = array_map(
            static fn (ProductVersion $row): int => $row->version,
            $page->items,
        );

        self::assertSame([5, 4], $versionsListed, 'History is newest-first.');

        $secondPage = $this->versions->listByProduct($productId, PageRequest::of(2, 2, 'id'));

        self::assertSame([3, 2], array_map(
            static fn (ProductVersion $row): int => $row->version,
            $secondPage->items,
        ));
    }

    public function testReasonAndActorArePersistedOnTransitionRows(): void
    {
        [$productId] = $this->stagedProduct('vers-reason');

        $this->versions->record(ProductVersion::record(
            $productId,
            2,
            'rejected',
            '{"version": 2}',
            'moderation decision: rejected',
            'Glyph coverage incomplete.',
            2,
        ));

        $row = db()->table('product_versions')->where('product_id', $productId)->get()->getRowArray();

        self::assertSame('Glyph coverage incomplete.', (string) $row['reason'], 'Transition reasons live in history (PRD §6.3 note).');
        self::assertSame('2', (string) $row['changed_by']);
    }

    /**
     * @return list{int, int} [productId, familyId]
     */
    private function stagedProduct(string $slug): array
    {
        $familyId  = CatalogTestDatabase::family(sprintf('%s Family', $slug));
        $productId = CatalogTestDatabase::product(7, $familyId, $slug);

        return [$productId, $familyId];
    }
}
