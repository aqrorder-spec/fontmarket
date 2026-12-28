<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Infrastructure\Models\ReviewModel;
use Modules\Engagement\Infrastructure\Models\ReviewReportModel;
use Modules\Engagement\Infrastructure\Repositories\DatabaseReviewReportRepository;
use Modules\Engagement\Infrastructure\Repositories\DatabaseReviewRepository;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ENG-01, 2026-12-28): every Engagement
 * write after a state check was an unconditional update(id, row) — the
 * TransitionGuard and the edit-window rule ran on the STALE read. These
 * lanes pin the conditional contract on the real SQLite schema: each write
 * carries the READ status (and, for a moderation decision, the READ
 * content) and answers the affected-rows verdict — a stale writer is
 * refused, never a silent overwrite.
 *
 * The three orders of PM4-ENG-01: (i) the owner's edit after the approval
 * — refused on status; (ii) approve × reject from one stale pending read —
 * the second is refused on status; (c) the owner's edit landing between the
 * moderator's read and write — the decision is refused on CONTENT (unseen
 * content never goes live, the owner's edit is never lost).
 *
 * @covers PM4-ENG-01
 */
final class EngagementConditionalWriteTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const ORIGINAL_BODY = 'Fixture review body long enough for the minimum.';
    private const EDITED_BODY   = 'Edited after the moderator read this content.';

    private ReviewRepositoryInterface $reviews;

    private ReviewReportRepositoryInterface $reports;

    protected function setUp(): void
    {
        parent::setUp();

        EngagementTestDatabase::user(4190);
        EngagementTestDatabase::user(4191);

        $this->reviews = new DatabaseReviewRepository(new ReviewModel());
        $this->reports = new DatabaseReviewReportRepository(new ReviewReportModel());

        // Child first (review_reports FK-RESTRICTs reviews).
        db()->table('review_reports')->truncate();
        db()->table('reviews')->truncate();
    }

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testAModerationWriteIsRefusedOnceTheStatusMovedOn(): void
    {
        $reviewId = $this->stagePendingReview('eng-cas-moderation');

        $first  = $this->reviews->find($reviewId);
        $second = $this->reviews->find($reviewId);

        $approve = $first->moderate(ReviewStatus::APPROVED, '', 4190, '2026-12-28 12:00:00');
        $reject  = $second->moderate(ReviewStatus::REJECTED, 'not allowed here', 4191, '2026-12-28 12:00:01');

        self::assertTrue($this->reviews->updateModeration($approve, $first->status), 'The first decision lands.');
        self::assertFalse($this->reviews->updateModeration($reject, $second->status), 'The stale decision is refused — never a silent overwrite.');

        $row = $this->row($reviewId);

        self::assertSame('approved', $row['status']);
        self::assertNull($row['moderation_reason']);
        self::assertSame(4190, (int) $row['moderated_by']);
    }

    public function testAModerationDecisionIsRefusedWhenTheOwnerEditedAfterTheModeratorRead(): void
    {
        $reviewId = $this->stagePendingReview('eng-cas-stale-content');

        $read = $this->reviews->find($reviewId);

        // The owner's edit lands AFTER the moderator's read.
        db()->table('reviews')->where('id', $reviewId)->update(['body' => self::EDITED_BODY]);

        $decision = $read->moderate(ReviewStatus::APPROVED, '', 4190, '2026-12-28 12:00:00');

        self::assertFalse($this->reviews->updateModeration($decision, $read->status), 'A decision made on content that changed under it is refused.');

        $row = $this->row($reviewId);

        self::assertSame('pending', $row['status'], 'Content nobody has seen never goes live.');
        self::assertSame(self::EDITED_BODY, $row['body'], 'The owner edit is not lost either.');
    }

    public function testAnOwnerEditIsRefusedOnceTheReviewLeftThePendingWindow(): void
    {
        $reviewId = $this->stagePendingReview('eng-cas-owner-edit');

        $read = $this->reviews->find($reviewId);

        self::assertTrue($this->reviews->updateModeration($read->moderate(ReviewStatus::APPROVED, '', 4190, '2026-12-28 12:00:00'), $read->status));

        $edited = $read->updateContent(5, 'Edited title', 'Edited after the approval was recorded.');

        self::assertFalse($this->reviews->updateContent($edited, $read->status), 'The owner write carries the READ status — approved is not pending.');

        $row = $this->row($reviewId);

        self::assertSame(self::ORIGINAL_BODY, $row['body'], 'Unseen content never lands on an approved review.');
        self::assertSame('approved', $row['status']);
    }

    public function testAnOwnerEditLandsWhileTheReviewIsStillPending(): void
    {
        $reviewId = $this->stagePendingReview('eng-cas-owner-ok');

        $read   = $this->reviews->find($reviewId);
        $edited = $read->updateContent(2, 'Two stars now', 'A perfectly valid owner edit of a pending review.');

        self::assertTrue($this->reviews->updateContent($edited, $read->status), 'The unchanged row accepts the edit.');
        self::assertSame('A perfectly valid owner edit of a pending review.', $this->row($reviewId)['body']);
    }

    public function testADeleteIsRefusedOnceAlreadyDeleted(): void
    {
        $reviewId = $this->stagePendingReview('eng-cas-delete');

        self::assertTrue($this->reviews->markDeleted($reviewId, '2026-12-28 12:00:00'));
        self::assertFalse($this->reviews->markDeleted($reviewId, '2026-12-28 12:00:01'), 'The second delete is refused — the row already left.');

        self::assertSame('2026-12-28 12:00:00', $this->row($reviewId)['deleted_at']);
    }

    public function testAReportResolutionIsRefusedOnceResolved(): void
    {
        $reviewId = $this->stagePendingReview('eng-cas-report');
        $reportId = EngagementTestDatabase::report($reviewId, 4102);

        $first  = $this->reports->find($reportId);
        $second = $this->reports->find($reportId);

        $dismiss = $first->resolve(ReviewReportStatus::DISMISSED, 4190, 'fine as it is', '2026-12-28 12:00:00');
        $confirm = $second->resolve(ReviewReportStatus::CONFIRMED, 4191, 'not fine', '2026-12-28 12:00:01');

        self::assertTrue($this->reports->updateResolution($dismiss, $first->status));
        self::assertFalse($this->reports->updateResolution($confirm, $second->status), 'The second resolution is refused — history is immutable.');

        self::assertSame('dismissed', db()->table('review_reports')->where('id', $reportId)->get()->getRowArray()['status']);
    }

    private function stagePendingReview(string $slug): int
    {
        return EngagementTestDatabase::review(EngagementTestDatabase::publishedProduct($slug), 4101, 4, 'pending');
    }

    /** @return array<string, mixed> */
    private function row(int $reviewId): array
    {
        return db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();
    }
}
