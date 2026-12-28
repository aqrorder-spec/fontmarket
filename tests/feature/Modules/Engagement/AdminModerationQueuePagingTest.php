<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ENG-03, 2026-12-28): the moderation
 * queues could not page — AdminReviewModerationController::index passed a
 * hardcoded page 1 (× MODERATION_PAGE_SIZE 20, newest-first) to both
 * queues. Reviews are PRE-moderated: with 21 pending reviews the OLDEST
 * one was on no queue page at all. Both queues now resolve their page
 * through the kernel's PageRequest (page / reportsPage); the queue ORDER is
 * unchanged (newest-first — an owner decision recorded open in the audit).
 *
 * @covers PM4-ENG-03
 */
final class AdminModerationQueuePagingTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const QUEUE_SIZE = 20;

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testPageTwoOfTheReviewQueueShowsTheOldestPendingReview(): void
    {
        [$oldestBuyer, $newestBuyer] = $this->stagePendingReviews('eng-feat-queue-page');

        $this->loginAsGroup('moderator');

        $first = $this->get('admin/reviews?status=pending');

        $first->assertStatus(200);
        $first->assertSee('eng-user-' . $newestBuyer);
        $first->assertDontSee('eng-user-' . $oldestBuyer); // the oldest is not on page 1

        $second = $this->get('admin/reviews?status=pending&page=2');

        $second->assertStatus(200);
        $second->assertSee('eng-user-' . $oldestBuyer); // page 2 reaches the longest-waiting review
        $second->assertDontSee('eng-user-' . $newestBuyer);
    }

    public function testPageTwoOfTheReportQueueShowsTheOldestOpenReport(): void
    {
        [$oldestReason, $newestReason] = $this->stageOpenReports();

        $this->loginAsGroup('moderator');

        $first = $this->get('admin/reviews');

        $first->assertStatus(200);
        $first->assertSee($newestReason);
        $first->assertDontSee($oldestReason); // the oldest is not on page 1

        $second = $this->get('admin/reviews?reportsPage=2');

        $second->assertStatus(200);
        $second->assertSee($oldestReason); // page 2 reaches the longest-waiting report
        $second->assertDontSee($newestReason);
    }

    public function testAHugePageNumberAnswers200NotAnError(): void
    {
        $this->stagePendingReviews('eng-feat-queue-huge');

        $this->loginAsGroup('moderator');

        // A 20-digit page passed is_natural and used to overflow the offset
        // (PM3-SHARED-01): the kernel clamp answers an empty page, never a
        // TypeError.
        $this->get('admin/reviews?page=99999999999999999999&reportsPage=99999999999999999999')->assertStatus(200);
    }

    /**
     * QUEUE_SIZE + 1 pending reviews by distinct buyers on one product.
     * The buyer labels are unique per review (eng-user-<id>).
     *
     * @return array{0: int oldest buyer, 1: int newest buyer}
     */
    private function stagePendingReviews(string $slug): array
    {
        $productId = EngagementTestDatabase::publishedProduct($slug);

        $oldest = 0;
        $newest = 0;

        for ($i = 0; $i <= self::QUEUE_SIZE; $i++) {
            $buyerId = 4300 + $i;

            EngagementTestDatabase::user($buyerId);
            EngagementTestDatabase::review($productId, $buyerId, 4, 'pending');

            $oldest = $oldest === 0 ? $buyerId : $oldest;
            $newest = $buyerId;
        }

        return [$oldest, $newest];
    }

    /**
     * QUEUE_SIZE + 1 open reports by distinct reporters on one approved
     * review; each carries a unique reason (the queue renders it).
     *
     * @return array{0: string oldest reason, 1: string newest reason}
     */
    private function stageOpenReports(): array
    {
        $productId = EngagementTestDatabase::publishedProduct('eng-feat-queue-reports');
        $reviewId  = EngagementTestDatabase::review($productId, 4299, 4, 'approved');

        $oldest = '';
        $newest = '';

        for ($i = 0; $i <= self::QUEUE_SIZE; $i++) {
            $reason = sprintf('Paging report reason number %02d', $i);

            EngagementTestDatabase::report($reviewId, 4350 + $i, ['reason' => $reason]);

            $oldest = $oldest === '' ? $reason : $oldest;
            $newest = $reason;
        }

        return [$oldest, $newest];
    }

    private function stageUser(): int
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'eng_queue_' . $suffix,
            'email'    => 'eng_queue_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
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
