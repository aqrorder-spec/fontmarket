<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Engagement\Application\DTO\ReviewView;
use Modules\Engagement\Application\Queries\ReviewQuery;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Infrastructure\Models\ReviewModel;
use Modules\Engagement\Infrastructure\Repositories\DatabaseReviewRepository;
use Common\Pagination\PageRequest;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Review repository + query over the real SQLite schema (PRD §6.11;
 * ADR-0026): insert/read round-trips, the UNIQUE(buyer, product)
 * duplicate floor, the public listing's approved+non-deleted gate with
 * reviewer labels, the computed rating counts (never materialized), and
 * the moderation queue lane.
 *
 * @covers ENG-001 ENG-002
 */
final class ReviewRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private ReviewRepositoryInterface $reviews;

    private const PRODUCT = 601;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productId = EngagementTestDatabase::publishedProduct('eng-int-review-product');
        $this->reviews   = new DatabaseReviewRepository(new ReviewModel());

        // Child first (review_reports FK-RESTRICTs reviews).
        db()->table('review_reports')->truncate();
        db()->table('reviews')->truncate();
    }

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function stageReview(int $buyerId, int $rating, string $status, array $overrides = []): int
    {
        return EngagementTestDatabase::review($this->productId, $buyerId, $rating, $status, $overrides);
    }

    public function testInsertRoundTripsThroughTheEntity(): void
    {
        EngagementTestDatabase::user(101);

        $stored = $this->reviews->insert(
            Review::submit($this->productId, 101, 4, 'Round trip', 'Integration lane body long enough.'),
        );

        self::assertNotNull($stored->id);
        self::assertSame(ReviewStatus::PENDING, $stored->status);
        self::assertSame(4, $stored->rating);
        self::assertSame('Round trip', $stored->title);

        $reread = $this->reviews->find((int) $stored->id);
        self::assertNotNull($reread);
        self::assertSame($stored->buyerId, $reread->buyerId);
    }

    public function testUniqueBuyerProductConstraintEnforcesTheDuplicatePolicy(): void
    {
        EngagementTestDatabase::user(102);

        $this->reviews->insert(Review::submit($this->productId, 102, 5, null, 'First submission wins the row.'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('constraint');

        $this->reviews->insert(Review::submit($this->productId, 102, 1, null, 'Second submission violates the policy.'));
    }

    public function testPublicListingRendersApprovedNonDeletedOnly(): void
    {
        EngagementTestDatabase::user(110);
        EngagementTestDatabase::user(111);
        EngagementTestDatabase::user(117);
        EngagementTestDatabase::user(118);
        EngagementTestDatabase::user(119);

        // One buyer per review: UNIQUE(buyer_id, product_id).
        $this->stageReview(110, 5, 'approved');
        $this->stageReview(111, 3, 'pending');
        $this->stageReview(117, 4, 'rejected');
        $this->stageReview(118, 2, 'suspended');
        $this->stageReview(119, 1, 'approved', ['deleted_at' => '2026-12-23 09:00:00']);

        $page  = new ReviewQuery($this->reviews)->listPublicForProduct(
            $this->productId,
            PageRequest::of(1, 10, 'newest'),
        );
        $views = array_map(static fn (ReviewView $view): array => $view->toArray(), $page->items);

        self::assertCount(1, $views, 'only the approved non-deleted review is public');
        self::assertSame(5, $views[0]['rating']);
        self::assertSame(1, $page->total);
    }

    public function testRatingCountsCoverPublicRowsOnly(): void
    {
        EngagementTestDatabase::user(112);
        EngagementTestDatabase::user(113);
        EngagementTestDatabase::user(114);
        EngagementTestDatabase::user(115);

        $this->stageReview(112, 5, 'approved');
        $this->stageReview(113, 5, 'approved');
        $this->stageReview(114, 2, 'approved');
        $this->stageReview(115, 1, 'pending');

        $counts = $this->reviews->ratingCountsForProduct($this->productId);

        self::assertSame(2, $counts[5] ?? 0);
        self::assertSame(1, $counts[2] ?? 0);
        self::assertArrayNotHasKey(1, $counts, 'pending rows never feed the aggregate');
    }

    public function testSummaryAveragesOverThePublicRows(): void
    {
        EngagementTestDatabase::user(115);
        EngagementTestDatabase::user(116);

        $this->stageReview(115, 5, 'approved');
        $this->stageReview(116, 3, 'approved');

        $summary = (new ReviewQuery($this->reviews))->ratingSummary($this->productId)->toArray();

        self::assertSame(2, $summary['total_reviews']);
        self::assertSame(4.0, $summary['average_rating']);
    }

    public function testModerationQueueListsNonDeletedReviews(): void
    {
        EngagementTestDatabase::user(120);
        EngagementTestDatabase::user(121);

        $pending = $this->stageReview(120, 4, 'pending');
        $this->stageReview(121, 5, 'approved', ['deleted_at' => '2026-12-23 09:00:00']);

        $queue = $this->reviews->listForModeration(null, 1, 20);

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $queue);

        self::assertContains($pending, $ids);
        self::assertCount(1, $ids, 'owner-withdrawn rows leave the actionable queue');
    }
}
