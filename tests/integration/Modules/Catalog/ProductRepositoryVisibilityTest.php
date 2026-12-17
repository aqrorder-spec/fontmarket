<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Pagination\PageRequest;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Infrastructure\Repositories\ProductRepository;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Product repository visibility scopes (CAT-007 read side + CAT-001
 * creator scope) on the SQLite tests group:
 *   - public listing/detail: status = published ONLY (REA-MAP invariant 1);
 *   - moderation queue: submitted + under_review + suspended;
 *   - creator scope: own rows regardless of status.
 *
 * @covers CAT-001 CAT-007
 */
final class ProductRepositoryVisibilityTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const CREATOR = 7;

    private ProductRepository $products;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::CREATOR]);

        $this->products = new ProductRepository(
            new \Modules\Catalog\Infrastructure\Models\ProductsModel(),
        );
    }

    public function testPublicListingReturnsPublishedOnly(): void
    {
        $this->stageProductMatrix();

        $page = $this->products->listPublished([], new PageRequest(1, 24, 'newest'));

        $statuses = array_map(
            static fn (array $row): string => (string) $row['status'],
            $page->items,
        );

        // Every non-published status — draft, submitted, under_review,
        // changes_requested, approved, suspended, rejected, archived — must
        // stay invisible (CAT-007: only eligible statuses appear publicly).
        self::assertSame([ProductStatus::PUBLISHED->value], array_unique($statuses));
        self::assertSame(1, $page->total);

        $row = $page->items[0];

        self::assertSame('vis-published', (string) $row['slug']);
        self::assertSame('Published Family', (string) $row['family_name'], 'Listing projection joins family identity.');
        self::assertSame('Ghost Foundry', (string) $row['foundry']);
    }

    public function testPublicDetailBySlugIsPublishedOnly(): void
    {
        $this->stageProductMatrix();

        $published = $this->products->findPublishedBySlug('vis-published');

        self::assertNotNull($published);
        self::assertSame(ProductStatus::PUBLISHED->value, (string) $published['status']);

        // Draft (CAT-001) and every other non-published status stay hidden
        // even when the slug is known.
        foreach ([
            'vis-draft', 'vis-submitted', 'vis-under-review', 'vis-changes',
            'vis-approved', 'vis-suspended', 'vis-rejected', 'vis-archived',
        ] as $slug) {
            self::assertNull(
                $this->products->findPublishedBySlug($slug),
                sprintf('%s must not resolve publicly.', $slug),
            );
        }

        self::assertNull($this->products->findPublishedBySlug('vis-unknown'));
    }

    public function testModerationQueueListsActionableStatuses(): void
    {
        $this->stageProductMatrix();

        $page = $this->products->listForModeration(
            [
                ProductStatus::SUBMITTED->value,
                ProductStatus::UNDER_REVIEW->value,
                ProductStatus::SUSPENDED->value,
            ],
            new PageRequest(1, 24, 'updated'),
        );

        $statuses = array_map(
            static fn (array $row): string => (string) $row['status'],
            $page->items,
        );

        sort($statuses);

        self::assertSame(
            [
                ProductStatus::SUBMITTED->value,
                ProductStatus::SUSPENDED->value,
                ProductStatus::UNDER_REVIEW->value,
            ],
            $statuses,
        );
        self::assertSame(3, $page->total);
    }

    public function testCreatorScopeReturnsOwnProductsInEveryStatus(): void
    {
        $this->stageProductMatrix();

        $page = $this->products->listByCreator(self::CREATOR, new PageRequest(1, 24, 'updated'));

        // CAT-001: the creator sees own drafts and everything else.
        self::assertSame(9, $page->total);
        self::assertContains('vis-draft', array_map(
            static fn (array $row): string => (string) $row['slug'],
            $page->items,
        ));
    }

    public function testCreatorScopeFiltersToStatuses(): void
    {
        $this->stageProductMatrix();

        $page = $this->products->listByCreator(
            self::CREATOR,
            new PageRequest(1, 24, 'updated'),
            [ProductStatus::DRAFT->value],
        );

        self::assertSame(1, $page->total);
        self::assertSame('vis-draft', (string) $page->items[0]['slug']);
    }

    public function testSlugExistsIgnoresTheCurrentRow(): void
    {
        $this->stageProductMatrix();

        self::assertTrue($this->products->slugExists('vis-draft'));
        self::assertFalse($this->products->slugExists('vis-unknown'));
    }

    /**
     * Stage one product per status under a single creator.
     */
    private function stageProductMatrix(): void
    {
        $statuses = [
            'vis-draft'        => ProductStatus::DRAFT->value,
            'vis-submitted'    => ProductStatus::SUBMITTED->value,
            'vis-under-review' => ProductStatus::UNDER_REVIEW->value,
            'vis-changes'      => ProductStatus::CHANGES_REQUESTED->value,
            'vis-approved'     => ProductStatus::APPROVED->value,
            'vis-published'    => ProductStatus::PUBLISHED->value,
            'vis-suspended'    => ProductStatus::SUSPENDED->value,
            'vis-rejected'     => ProductStatus::REJECTED->value,
            'vis-archived'     => ProductStatus::ARCHIVED->value,
        ];

        foreach ($statuses as $slug => $status) {
            $familyName = $slug === 'vis-published'
                ? 'Published Family'
                : sprintf('%s Family', $slug);

            $familyId  = CatalogTestDatabase::family($familyName, ['foundry' => 'Ghost Foundry']);
            $productId = CatalogTestDatabase::product(self::CREATOR, $familyId, $slug, $status);

            if ($status === ProductStatus::PUBLISHED->value) {
                db()->table('products')->where('id', $productId)->update([
                    'published_at' => '2026-12-18 11:00:00',
                ]);
            }
        }
    }
}
