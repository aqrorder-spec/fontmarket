<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Engagement\Domain\Entities\ReviewReport;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;
use Modules\Engagement\Infrastructure\Models\ReviewModel;
use Modules\Engagement\Infrastructure\Models\ReviewReportModel;
use Modules\Engagement\Infrastructure\Repositories\DatabaseReviewReportRepository;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Review-report repository over the real SQLite schema (PRD §6.11;
 * ADR-0026 §6): insert round-trips, the UNIQUE(review, reporter) floor,
 * the open moderation queue joined with review context, the per-review
 * evidence listing, and the immutable-history resolution update.
 *
 * @covers ENG-003
 */
final class ReviewReportRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabaseReviewReportRepository $reports;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productId = EngagementTestDatabase::publishedProduct('eng-int-report-product');
        $this->reports   = new DatabaseReviewReportRepository(new ReviewReportModel());

        db()->table('review_reports')->truncate();
        db()->table('reviews')->truncate();
    }

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testInsertStartsOpenAndRoundTrips(): void
    {
        EngagementTestDatabase::user(130); // review buyer
        EngagementTestDatabase::user(131); // reporter (review_reports.reporter_id FK anchor)
        $reviewId = EngagementTestDatabase::review($this->productId, 130, 5, 'approved');

        $stored = $this->reports->insert(ReviewReport::file($reviewId, 131, 'Spam', 'Ad copy body.'));

        self::assertSame(ReviewReportStatus::OPEN, $stored->status);
        self::assertSame($reviewId, $stored->reviewId);
        self::assertSame(131, $stored->reporterId);
        self::assertSame('Ad copy body.', $stored->details);
    }

    public function testUniqueReviewReporterConstraintEnforcesThePolicy(): void
    {
        EngagementTestDatabase::user(132); // review buyer
        EngagementTestDatabase::user(133); // reporter (FK anchor)
        $reviewId = EngagementTestDatabase::review($this->productId, 132, 4, 'approved');

        $this->reports->insert(ReviewReport::file($reviewId, 133, 'Spam', null));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('constraint');

        $this->reports->insert(ReviewReport::file($reviewId, 133, 'Spam again', null));
    }

    public function testOpenQueueJoinsReviewContext(): void
    {
        EngagementTestDatabase::user(134); // review buyer
        EngagementTestDatabase::user(135); // reporter (FK anchor)
        $reviewId = EngagementTestDatabase::review($this->productId, 134, 2, 'approved');

        $this->reports->insert(ReviewReport::file($reviewId, 135, 'Off-topic', null));

        $queue = $this->reports->listOpenQueue(1, 20);

        $matching = array_values(array_filter(
            $queue,
            static fn (array $row): bool => (int) $row['review_id'] === $reviewId,
        ));

        self::assertNotEmpty($matching);
        self::assertSame(2, (int) $matching[0]['rating'], 'the queue carries the review context');
        self::assertSame('approved', (string) $matching[0]['review_status']);
    }

    public function testResolutionMovesTheReportOutOfTheQueue(): void
    {
        EngagementTestDatabase::user(136); // review buyer
        EngagementTestDatabase::user(137); // reporter (FK anchor)
        EngagementTestDatabase::user(9);   // the resolving moderator (review_reports.moderated_by FK anchor — the lane used to ride on an earlier test's row)
        $reviewId = EngagementTestDatabase::review($this->productId, 136, 3, 'approved');

        $stored = $this->reports->insert(ReviewReport::file($reviewId, 137, 'Spam', null));

        $resolved = $stored->resolve(ReviewReportStatus::DISMISSED, 9, 'Not actionable', '2026-12-23 12:00:00');

        // PM4-ENG-01: the write carries the READ status and answers a verdict.
        self::assertTrue($this->reports->updateResolution($resolved, $stored->status));
        self::assertFalse($this->reports->updateResolution($resolved, $stored->status), 'a resolved report never resolves twice');

        $queue = $this->reports->listOpenQueue(1, 20);

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $queue);

        self::assertNotContains((int) $stored->id, $ids);

        $reread = $this->reports->find((int) $stored->id);
        self::assertSame(ReviewReportStatus::DISMISSED, $reread->status);
        self::assertSame('Not actionable', $reread->moderationReason);
    }
}
