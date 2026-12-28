<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-COV-01 c/e, 2026-12-28): the three
 * Engagement route registrations with ZERO HTTP coverage, driven over HTTP
 * for the first time —
 *
 *   POST /reviews/{id}/report   — a report on a visible review joins the
 *                                 open queue (audited), a second report by
 *                                 the same reporter is refused, a guest is
 *                                 redirected to login and lands nothing;
 *   GET  /account/wishlists      — the owner sees their own lists, never
 *                                 anyone else's; a guest is redirected;
 *   POST /catalog/products/{slug}/reviews — the route group carries NO
 *                                 session filter, so the controller's own
 *                                 redirect is the only guest floor.
 *
 * plus the PM4-ENG-04 input-integrity lane: a report can no longer be
 * resolved through ANOTHER review's URL (the URL reviewId is now checked
 * against the report's review_id — a mismatch is a 404, permission first).
 *
 * @covers PM4-COV-01 PM4-ENG-04
 */
final class EngagementRouteCoverageTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // POST /reviews/{id}/report
    // ----------------------------------------------------------------

    public function testAReportOnAVisibleReviewJoinsTheOpenQueue(): void
    {
        $reviewId = $this->stageApprovedReview('eng-cov-report-filed');
        $reporter = $this->stageUser();

        $this->loginShieldUserById($reporter);

        $result = $this->post("reviews/{$reviewId}/report", $this->withCsrf([
            'reason'  => 'spam',
            'details' => 'This review only advertises another store.',
        ]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $report = db()->table('review_reports')->where('review_id', $reviewId)->where('reporter_id', $reporter)->get()->getRowArray();

        self::assertNotNull($report, 'the report row lands');
        self::assertSame('open', $report['status'], 'reports join the moderation queue open — never auto-suspend');

        self::assertSame(1, db()->table('audit_logs')->where('action', 'engagement.review_reported')->countAllResults());
        self::assertSame('approved', db()->table('reviews')->where('id', $reviewId)->get()->getRowArray()['status'], 'the reported review is untouched');
    }

    public function testASecondReportByTheSameReporterIsRefused(): void
    {
        $reviewId = $this->stageApprovedReview('eng-cov-report-twice');
        $reporter = $this->stageUser();

        EngagementTestDatabase::report($reviewId, $reporter);

        $this->loginShieldUserById($reporter);

        $result = $this->post("reviews/{$reviewId}/report", $this->withCsrf(['reason' => 'spam']));

        $result->assertStatus(302);
        self::assertSame(1, db()->table('review_reports')->where('review_id', $reviewId)->countAllResults(), 'one report per review/reporter');
    }

    public function testAGuestReportIsRedirectedToLoginAndLandsNothing(): void
    {
        $reviewId = $this->stageApprovedReview('eng-cov-report-guest');

        $result = $this->post("reviews/{$reviewId}/report", $this->withCsrf(['reason' => 'spam']));

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
        self::assertSame(0, db()->table('review_reports')->countAllResults(), 'the session filter is the guest floor');
    }

    // ----------------------------------------------------------------
    // GET /account/wishlists + the public submit route's guest posture
    // ----------------------------------------------------------------

    public function testTheAccountWishlistsPageListsTheOwnersWishlistsOnly(): void
    {
        $owner = $this->stageUser();
        $other = $this->stageUser();

        EngagementTestDatabase::wishlist($owner, 'Owner private collection');
        EngagementTestDatabase::wishlist($other, 'Someone else collection');

        $this->loginShieldUserById($owner);

        $result = $this->get('account/wishlists');

        $result->assertStatus(200);
        $result->assertSee('Owner private collection');
        $result->assertDontSee('Someone else collection');
    }

    public function testAGuestIsRedirectedFromTheAccountWishlistsPage(): void
    {
        $result = $this->get('account/wishlists');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    public function testAGuestSubmissionOnThePublicReviewRouteIsRedirectedToLogin(): void
    {
        EngagementTestDatabase::publishedProduct('eng-cov-guest-submit');

        // The route group has NO session filter (only the ratelimit): the
        // controller's own redirect is the only guest floor.
        $result = $this->post('catalog/products/eng-cov-guest-submit/reviews', $this->withCsrf([
            'rating' => 5,
            'body'   => 'A guest trying to leave a review behind.',
        ]));

        $result->assertStatus(302);
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
        self::assertSame(0, db()->table('reviews')->countAllResults(), 'a guest submission never lands');
    }

    // ----------------------------------------------------------------
    // PM4-ENG-04: the report resolution's URL integrity
    // ----------------------------------------------------------------

    public function testResolvingAReportThroughAnotherReviewsUrlIsANotFound(): void
    {
        $reportedReview  = $this->stageApprovedReview('eng-cov-resolve-reported');
        $unrelatedReview = $this->stageApprovedReview('eng-cov-resolve-unrelated');

        $reportId = EngagementTestDatabase::report($reportedReview, 4500);

        $this->loginAsGroup('moderator');

        $result = $this->post("admin/reviews/{$unrelatedReview}/reports", $this->withCsrf([
            'report_id'  => $reportId,
            'resolution' => 'dismissed',
            'reason'     => 'resolved through the wrong review page',
        ]));

        $result->assertStatus(404);
        self::assertSame('open', db()->table('review_reports')->where('id', $reportId)->get()->getRowArray()['status'], 'the report is untouched through a foreign URL');
    }

    public function testResolvingAReportThroughItsOwnReviewUrlStillLands(): void
    {
        $reviewId = $this->stageApprovedReview('eng-cov-resolve-own');

        $reportId = EngagementTestDatabase::report($reviewId, 4501);

        $this->loginAsGroup('moderator');

        $result = $this->post("admin/reviews/{$reviewId}/reports", $this->withCsrf([
            'report_id'  => $reportId,
            'resolution' => 'dismissed',
            'reason'     => 'fine as it is',
        ]));

        $result->assertStatus(302);
        self::assertSame('dismissed', db()->table('review_reports')->where('id', $reportId)->get()->getRowArray()['status']);
    }

    // ----------------------------------------------------------------
    // Staging helpers (the AdminReviewModerationTest pattern)
    // ----------------------------------------------------------------

    private function stageApprovedReview(string $slug): int
    {
        $productId = EngagementTestDatabase::publishedProduct($slug);

        EngagementTestDatabase::user(4499);

        return EngagementTestDatabase::review($productId, 4499, 4, 'approved');
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    private function stageUser(): int
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'eng_cov_' . $suffix,
            'email'    => 'eng_cov_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
    }

    private function loginShieldUserById(int $userId): void
    {
        helper('auth');

        $user = model(\CodeIgniter\Shield\Models\UserModel::class)->findById($userId);
        $user?->addGroup('buyer');

        $this->loginShieldUser($user);
    }

    private function loginAsGroup(string $group): void
    {
        helper('auth');

        $userId = $this->stageUser();
        $user   = model(\CodeIgniter\Shield\Models\UserModel::class)->findById($userId);
        $user?->addGroup($group);

        $this->loginShieldUser($user);
    }
}
