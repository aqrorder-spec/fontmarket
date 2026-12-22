<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Admin review moderation surface over HTTP (PRD v2.2 §6.11;
 * ADR-0026): the session + engagement.reviews.moderate gates (buyer
 * bounced; moderator + admin pass), the approve/reject/suspend
 * decisions with their reason floor and legal-transition enforcement,
 * the audit trail, and the report lane — reports join the queue, are
 * resolved explicitly, and a confirmed report never auto-suspends the
 * review.
 *
 * @covers ENG-002 ENG-003
 */
final class AdminReviewModerationTest extends TestCase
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

    /**
     * @param array<string, mixed> $overrides
     */
    private function stagedReview(string $slug, int $buyerId, string $status, array $overrides = []): int
    {
        $productId = EngagementTestDatabase::publishedProduct($slug);
        EngagementTestDatabase::user($buyerId);

        return EngagementTestDatabase::review($productId, $buyerId, 4, $status, $overrides);
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $result = $this->get('admin/reviews');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    public function testBuyerIsBouncedWithoutThePermission(): void
    {
        $buyerId = $this->stageUser();
        $this->loginShieldUserById($buyerId, 'buyer');

        $result = $this->get('admin/reviews');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('/admin', (string) $result->getRedirectUrl());
    }

    public function testModeratorSeesTheQueueAndApprovesAPendingReview(): void
    {
        $reviewId = $this->stagedReview('eng-feat-admin-approve', 300, 'pending');
        $this->loginAsGroup('moderator');

        $queue = $this->get('admin/reviews');
        $queue->assertStatus(200);
        $queue->assertSee('Review moderation', 'h1');

        $result = $this->post("admin/reviews/{$reviewId}/moderate", $this->withCsrf([
            'status' => 'approved',
            'reason' => '',
        ]));

        $result->assertStatus(302);

        $row = db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();

        self::assertSame('approved', $row['status']);
        self::assertNotNull($row['moderated_at']);
        self::assertNotNull($row['moderated_by']);

        $audit = db()->table('audit_logs')->where('action', 'engagement.review_moderated')->countAllResults();

        self::assertSame(1, $audit, 'the decision is audit-recorded');
    }

    public function testRejectionRequiresAReason(): void
    {
        $reviewId = $this->stagedReview('eng-feat-admin-reject', 301, 'pending');
        $this->loginAsGroup('moderator');

        $result = $this->post("admin/reviews/{$reviewId}/moderate", $this->withCsrf([
            'status' => 'rejected',
            'reason' => '   ',
        ]));

        $result->assertStatus(302);

        $row = db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();

        self::assertSame('pending', $row['status'], 'the refusal left the state untouched');
    }

    public function testIllegalTransitionIsRefused(): void
    {
        $reviewId = $this->stagedReview('eng-feat-admin-illegal', 302, 'rejected');
        $this->loginAsGroup('moderator');

        // rejected is terminal: rejected -> approved is not in the MAP.
        $result = $this->post("admin/reviews/{$reviewId}/moderate", $this->withCsrf([
            'status' => 'approved',
            'reason' => '',
        ]));

        $result->assertStatus(302);

        $row = db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();

        self::assertSame('rejected', $row['status']);
    }

    public function testReportFlowResolveWithoutAutoSuspension(): void
    {
        $productId = EngagementTestDatabase::publishedProduct('eng-feat-admin-report');
        EngagementTestDatabase::user(303);
        EngagementTestDatabase::user(304);

        $reviewId = EngagementTestDatabase::review($productId, 303, 2, 'approved');
        $reportId = EngagementTestDatabase::report($reviewId, 304);

        $this->loginAsGroup('moderator');

        // The queue shows the open report.
        $queue = $this->get('admin/reviews');
        $queue->assertSee('Fixture report reason');

        // Confirm the violation — the review status must NOT change.
        $result = $this->post("admin/reviews/{$reviewId}/reports", $this->withCsrf([
            'report_id'  => $reportId,
            'resolution' => 'confirmed',
            'reason'     => 'Confirmed off-topic content',
        ]));

        $result->assertStatus(302);

        $reportRow = db()->table('review_reports')->where('id', $reportId)->get()->getRowArray();

        self::assertSame('confirmed', $reportRow['status']);

        $reviewRow = db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();

        self::assertSame('approved', $reviewRow['status'], 'a confirmed report never auto-suspends the review');

        $audit = db()->table('audit_logs')->where('action', 'engagement.review_report_resolved')->countAllResults();

        self::assertSame(1, $audit);
    }

    public function testAdminSeesTheDetailWithModerationEvidence(): void
    {
        $reviewId = $this->stagedReview('eng-feat-admin-detail', 305, 'suspended', [
            'moderation_reason' => 'Fake endorsement pattern',
            'moderated_by'      => 9,
            'moderated_at'      => '2026-12-23 12:30:00',
        ]);
        $this->loginAsGroup('admin');

        $result = $this->get("admin/reviews/{$reviewId}");

        $result->assertStatus(200);
        $result->assertSee('Fake endorsement pattern');
        $result->assertSee('Moderation decision', 'h2');
    }

    // ----------------------------------------------------------------
    // Staging helpers (Promotion CouponsAdminTest pattern)
    // ----------------------------------------------------------------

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
            'username' => 'eng_admin_' . $suffix,
            'email'    => 'eng_admin_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
    }

    private function loginShieldUserById(int $userId, string $group): void
    {
        helper('auth');

        $user = model(\CodeIgniter\Shield\Models\UserModel::class)->findById($userId);
        $user?->addGroup($group);

        $this->loginShieldUser($user);
    }

    private function loginAsGroup(string $group): void
    {
        $userId = $this->stageUser();
        $this->loginShieldUserById($userId, $group);
    }
}
