<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Engagement;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Engagement\Application\Commands\DeleteOwnReview;
use Modules\Engagement\Application\Commands\ModerateReview;
use Modules\Engagement\Application\Commands\ModerateReviewReport;
use Modules\Engagement\Application\Commands\ReportReview;
use Modules\Engagement\Application\Commands\UpdateOwnReview;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Domain\Exceptions\DuplicateReviewReport;
use Modules\Engagement\Domain\Exceptions\ReviewNotFound;
use Tests\Support\Engagement\FixedClock;
use Tests\Support\Engagement\InMemoryReviewReportRepository;
use Tests\Support\Engagement\InMemoryReviewRepository;
use Tests\Support\Engagement\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * Own-review lifecycle + report lanes over the in-memory fakes
 * (PRD §6.11; ADR-0026): IDOR floors (other buyers' reviews are
 * invisible-404 for edit/delete), the pending-only edit window, soft
 * delete preserving evidence, report duplicate policy, the
 * auto-suspension ban (a confirmed report never touches the review
 * status), and the moderator permission gate.
 *
 * @covers ENG-002 ENG-003
 */
final class OwnReviewCommandsTest extends TestCase
{
    private const PRODUCT = 501;
    private const BUYER   = 77;
    private const OTHER   = 88;

    private InMemoryReviewRepository $reviews;

    private InMemoryReviewReportRepository $reports;

    private SpyAuditWriter $audit;

    private FixedClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reviews = new InMemoryReviewRepository();
        $this->reports = new InMemoryReviewReportRepository();
        $this->audit   = new SpyAuditWriter();
        $this->clock   = new FixedClock(); // 2026-12-23 12:00:00 (default)
    }

    private function actor(int $userId, array $permissions = []): ActorContext
    {
        return new ActorContext($userId, 'user@example.test', ['buyer'], $permissions, 'req_eng');
    }

    private function moderator(): ActorContext
    {
        return new ActorContext(9, 'mod@example.test', ['moderator'], [Permissions::ENGAGEMENT_REVIEWS_MODERATE], 'req_eng');
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function stagedReview(array $overrides = []): int
    {
        $row = array_merge([
            'id'         => 1,
            'product_id' => self::PRODUCT,
            'buyer_id'   => self::BUYER,
            'rating'     => 4,
            'title'      => null,
            'body'       => 'Staged review body long enough.',
            'status'     => 'pending',
            'deleted_at' => null,
        ], $overrides);

        $this->reviews->rows[] = $row;

        return (int) $row['id'];
    }

    // ----------------------------------------------------------------
    // UpdateOwnReview
    // ----------------------------------------------------------------

    public function testOwnerCanEditAPendingReview(): void
    {
        $reviewId = $this->stagedReview();

        (new UpdateOwnReview($this->reviews, $this->audit))->handle(
            $this->actor(self::BUYER),
            $reviewId,
            5,
            'Upgraded',
            'After more use I raised the rating.',
        );

        $stored = $this->reviews->find($reviewId);

        self::assertSame(5, $stored->rating);
        self::assertSame('Upgraded', $stored->title);
        self::assertSame('engagement.review_updated', $this->audit->actions()[0]);
    }

    public function testAnotherBuyerCannotEditTheReview(): void
    {
        $reviewId = $this->stagedReview();

        $this->expectException(AuthorizationDeniedException::class);

        (new UpdateOwnReview($this->reviews, $this->audit))->handle(
            $this->actor(self::OTHER),
            $reviewId,
            1,
            null,
            'Hijacking another buyer review must fail.',
        );
    }

    public function testApprovedReviewIsClosedForEdits(): void
    {
        $reviewId = $this->stagedReview(['status' => 'approved']);

        $this->expectException(\Modules\Engagement\Domain\Exceptions\InvalidReviewStatus::class);

        (new UpdateOwnReview($this->reviews, $this->audit))->handle(
            $this->actor(self::BUYER),
            $reviewId,
            3,
            null,
            'Editing a published review must fail.',
        );
    }

    // ----------------------------------------------------------------
    // DeleteOwnReview
    // ----------------------------------------------------------------

    public function testOwnerSoftDeleteHidesButKeepsTheRow(): void
    {
        $reviewId = $this->stagedReview(['status' => 'approved']);

        $productId = (new DeleteOwnReview($this->reviews, $this->audit, $this->clock))->handle(
            $this->actor(self::BUYER),
            $reviewId,
        );

        self::assertSame(self::PRODUCT, $productId);

        $stored = $this->reviews->find($reviewId);

        self::assertNotNull($stored, 'the moderation-evidence row survives');
        self::assertFalse($stored->isVisible());
        self::assertSame('2026-12-23 12:00:00', $stored->deletedAt);
    }

    public function testAnotherBuyerCannotDeleteTheReview(): void
    {
        $reviewId = $this->stagedReview();

        $this->expectException(AuthorizationDeniedException::class);

        (new DeleteOwnReview($this->reviews, $this->audit, $this->clock))->handle(
            $this->actor(self::OTHER),
            $reviewId,
        );
    }

    public function testUnknownReviewIsANotFound(): void
    {
        $this->expectException(ReviewNotFound::class);

        (new DeleteOwnReview($this->reviews, $this->audit, $this->clock))->handle(
            $this->actor(self::BUYER),
            404,
        );
    }

    // ----------------------------------------------------------------
    // ReportReview + ModerateReviewReport
    // ----------------------------------------------------------------

    public function testReportJoinsTheQueueWithoutSuspendingTheReview(): void
    {
        $reviewId = $this->stagedReview(['status' => 'approved']);

        $reportId = (new ReportReview($this->reviews, $this->reports, $this->audit))
            ->handle($this->actor(self::OTHER), $reviewId, 'Spam', 'Looks like ad copy.');

        $report = $this->reports->find($reportId);

        self::assertSame(ReviewReportStatus::OPEN, $report->status);
        self::assertSame($reviewId, $report->reviewId);

        // PRD/ADR: a report NEVER auto-suspends the review.
        self::assertSame('approved', $this->reviews->find($reviewId)->status->value);
    }

    public function testSecondReportByTheSameReporterIsRefused(): void
    {
        $reviewId = $this->stagedReview(['status' => 'approved']);

        $report = new ReportReview($this->reviews, $this->reports, $this->audit);
        $report->handle($this->actor(self::OTHER), $reviewId, 'Spam', null);

        $this->expectException(DuplicateReviewReport::class);

        $report->handle($this->actor(self::OTHER), $reviewId, 'Spam again', null);
    }

    public function testModeratorConfirmsAReportWithoutTouchingTheReview(): void
    {
        $reviewId = $this->stagedReview(['status' => 'approved']);

        $reportId = (new ReportReview($this->reviews, $this->reports, $this->audit))
            ->handle($this->actor(self::OTHER), $reviewId, 'Off-topic', null);

        (new ModerateReviewReport($this->reports, $this->audit, $this->clock))->handle(
            $this->moderator(),
            $reportId,
            ReviewReportStatus::CONFIRMED,
            'Confirmed off-topic',
        );

        self::assertSame('confirmed', $this->reports->find($reportId)->status->value);
        self::assertSame('approved', $this->reviews->find($reviewId)->status->value, 'the review decision is a SEPARATE action');

        self::assertContains('engagement.review_report_resolved', $this->audit->actions());
    }

    public function testModerationGateRefusesBuyers(): void
    {
        $reviewId = $this->stagedReview();

        $this->expectException(AuthorizationDeniedException::class);

        (new ModerateReview($this->reviews, $this->audit, $this->clock))->handle(
            $this->actor(self::BUYER),
            $reviewId,
            ReviewStatus::APPROVED,
            '',
        );
    }

    public function testModeratorApprovesAPendingReview(): void
    {
        $reviewId = $this->stagedReview();

        (new ModerateReview($this->reviews, $this->audit, $this->clock))->handle(
            $this->moderator(),
            $reviewId,
            ReviewStatus::APPROVED,
            '',
        );

        $stored = $this->reviews->find($reviewId);

        self::assertSame(ReviewStatus::APPROVED, $stored->status);
        self::assertTrue($stored->isVisible());
        self::assertContains('engagement.review_moderated', $this->audit->actions());
    }
}
