<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Engagement\Application\Contracts\ReviewQueryInterface;
use Modules\Engagement\Application\Contracts\WishlistQueryInterface;
use Modules\Engagement\Application\DTO\RatingSummary;
use Modules\Engagement\Application\Queries\AdminReviewQuery;
use Modules\Engagement\Config\Services as EngagementServices;
use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Entities\ReviewReport;
use Modules\Engagement\Application\DTO\WishlistView;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use ReflectionProperty;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM-RIDER-03 (PM-AUD-04 PM4-ENG-04 + PM-AUD-03 PM3-SRC-02, 2027-01-01):
 * the failure-mask family's three HTML surfaces — the review list, the
 * admin moderation queue, and the wishlist manager — rendered their
 * infrastructure failures as HTTP 200 "Loading … failed" pages, so a
 * real outage was invisible to clients, caches and status-code
 * monitoring (the Search index surface was remediated at PM3-SRC-02;
 * these three were the recorded remainder; the wishlist list is the
 * family's fourth member, verified this batch).
 *
 * Each lane injects the failure at the module's query seam (a throwing
 * double swapped into the service registry for the duration of the
 * request and restored in finally — the SearchResultsPageTest:274
 * instrument); the admin queue's double is the REAL AdminReviewQuery over
 * a throwing repository pair (the query class is final — the repository
 * seam is its own honest injection point).
 *
 * @covers PM4-ENG-04 PM3-SRC-02
 */
final class FailureMaskStatusTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private ?array $sharedBefore = null;

    protected function tearDown(): void
    {
        $this->restoreShared();
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testAReviewListInfrastructureFailureAnswers503(): void
    {
        EngagementTestDatabase::publishedProduct('eng-failure-mask-reviews');

        $this->swapShared('reviewQuery', new class () implements ReviewQueryInterface {
            public function listPublicForProduct(int $productId, PageRequest $page): PageResult
            {
                throw new \RuntimeException("SQLSTATE[42S22]: Unknown column 'reviews.rating_x' in 'where clause'");
            }

            public function ratingSummary(int $productId): RatingSummary
            {
                throw new \RuntimeException('unreachable in this lane');
            }

            public function findOwnReview(int $buyerId, int $productId): ?array
            {
                return null;
            }

            public function productIdOf(int $reviewId): ?int
            {
                return null;
            }
        });

        try {
            $result = $this->get('catalog/products/eng-failure-mask-reviews/reviews');
        } finally {
            $this->restoreShared();
        }

        $result->assertStatus(503);
        $result->assertSee('Loading reviews failed');
        $result->assertDontSee('SQLSTATE');
        $result->assertDontSee('rating_x');
    }

    public function testTheModerationQueueFailureAnswers503ForTheModerator(): void
    {
        $this->loginAsGroup('moderator');

        $failing = new \RuntimeException("SQLSTATE[42S22]: Unknown column 'reviews.status_x' in 'where clause'");

        $reviews = new class ($failing) implements ReviewRepositoryInterface {
            public function __construct(private readonly \RuntimeException $failure)
            {
            }

            public function find(int $reviewId): ?Review
            {
                throw $this->failure;
            }

            public function findByBuyerProduct(int $buyerId, int $productId): ?Review
            {
                throw $this->failure;
            }

            public function insert(Review $review): Review
            {
                throw $this->failure;
            }

            public function updateContent(Review $review, ReviewStatus $expectedStatus): bool
            {
                throw $this->failure;
            }

            public function updateModeration(Review $review, ReviewStatus $expectedStatus): bool
            {
                throw $this->failure;
            }

            public function markDeleted(int $reviewId, string $deletedAt): bool
            {
                throw $this->failure;
            }

            public function listPublicForProduct(int $productId, int $page, int $perPage): array
            {
                throw $this->failure;
            }

            public function countPublicForProduct(int $productId): int
            {
                throw $this->failure;
            }

            public function ratingCountsForProduct(int $productId): array
            {
                throw $this->failure;
            }

            public function listForModeration(?array $statuses, int $page, int $perPage): array
            {
                throw $this->failure;
            }

            public function countForModeration(?array $statuses): int
            {
                throw $this->failure;
            }
        };

        $reports = new class ($failing) implements ReviewReportRepositoryInterface {
            public function __construct(private readonly \RuntimeException $failure)
            {
            }

            public function find(int $reportId): ?ReviewReport
            {
                throw $this->failure;
            }

            public function findByReviewReporter(int $reviewId, int $reporterId): ?ReviewReport
            {
                throw $this->failure;
            }

            public function insert(ReviewReport $report): ReviewReport
            {
                throw $this->failure;
            }

            public function updateResolution(ReviewReport $report, ReviewReportStatus $expectedStatus): bool
            {
                throw $this->failure;
            }

            public function listOpenQueue(int $page, int $perPage): array
            {
                throw $this->failure;
            }

            public function countOpenQueue(): int
            {
                throw $this->failure;
            }

            public function listForReview(int $reviewId): array
            {
                throw $this->failure;
            }
        };

        // The REAL query class over the throwing pair — the queue's own
        // read path (queue → listForModeration) carries the failure.
        $this->swapShared('adminReviewQuery', new AdminReviewQuery($reviews, $reports));

        try {
            $result = $this->get('admin/reviews');
        } finally {
            $this->restoreShared();
        }

        $result->assertStatus(503);
        $result->assertSee('Loading the moderation queue failed');
        $result->assertDontSee('SQLSTATE');
        $result->assertDontSee('status_x');
    }

    public function testAWishlistListFailureAnswers503(): void
    {
        $this->loginAsGroup('buyer');

        $this->swapShared('wishlistQuery', new class () implements WishlistQueryInterface {
            public function listForOwner(int $ownerId, PageRequest $page): PageResult
            {
                throw new \RuntimeException("SQLSTATE[42S22]: Unknown column 'wishlists.name_x' in 'where clause'");
            }

            public function findForViewer(int $wishlistId, ?int $viewerId): ?WishlistView
            {
                return null;
            }

            public function containsProduct(int $wishlistId, int $productId): bool
            {
                return false;
            }
        });

        try {
            $result = $this->get('account/wishlists');
        } finally {
            $this->restoreShared();
        }

        $result->assertStatus(503);
        $result->assertSee('Loading wishlists failed');
        $result->assertDontSee('SQLSTATE');
        $result->assertDontSee('name_x');
    }

    // ----------------------------------------------------------------

    /**
     * Swap one resolved shared service for the duration of one request.
     */
    private function swapShared(string $name, object $double): void
    {
        $shared           = new ReflectionProperty(EngagementServices::class, 'shared');
        $this->sharedBefore = $shared->getValue();

        $value        = $shared->getValue();
        $value[$name] = $double;
        $shared->setValue(null, $value);
    }

    private function restoreShared(): void
    {
        if ($this->sharedBefore === null) {
            return;
        }

        $shared = new ReflectionProperty(EngagementServices::class, 'shared');
        $shared->setValue(null, $this->sharedBefore);

        $this->sharedBefore = null;
    }

    private function loginAsGroup(string $group): void
    {
        $userId = EngagementTestDatabase::user(421);

        $user = model(\CodeIgniter\Shield\Models\UserModel::class)->findById($userId);
        $user?->addGroup($group);

        $this->loginShieldUser($user);
    }
}
