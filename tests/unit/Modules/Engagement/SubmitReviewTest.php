<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Engagement;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Modules\Engagement\Application\Commands\SubmitReview;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Domain\Exceptions\DuplicateReview;
use Modules\Engagement\Domain\Exceptions\ReviewNotEligible;
use Tests\Support\Engagement\FakeReviewEligibilityQuery;
use Tests\Support\Engagement\InMemoryReviewRepository;
use Tests\Support\Engagement\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * SubmitReview use case over the in-memory lane (PRD §6.11: "Buyer
 * hanya dapat memberikan review sesuai purchase/eligibility policy";
 * ADR-0026): the fixed execution order — actor floor, verified-purchase
 * eligibility (License seam), duplicate policy, entity floor, atomic
 * insert + audit — and the concurrent-submission race translated to
 * the DuplicateReview domain conflict.
 *
 * @covers ENG-001
 */
final class SubmitReviewTest extends TestCase
{
    private const PRODUCT = 501;

    private InMemoryReviewRepository $reviews;

    private FakeReviewEligibilityQuery $eligibility;

    private SpyAuditWriter $audit;

    private SubmitReview $command;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reviews    = new InMemoryReviewRepository();
        $this->eligibility = new FakeReviewEligibilityQuery();
        $this->audit      = new SpyAuditWriter();
        $this->command    = new SubmitReview($this->reviews, $this->eligibility, $this->audit);
    }

    private function buyer(int $userId = 77): ActorContext
    {
        return new ActorContext($userId, 'buyer@example.test', ['buyer'], [], 'req_eng');
    }

    /**
     * PM-RIDER-01 (PM-AUD-04 PM4-ENG-02, 2026-12-30): the entity floor
     * runs FIRST — an invalid rating answers the SHAPE refusal without
     * spending the eligibility read (before the fix the command burned a
     * License read and answered the eligibility refusal for an input
     * that never could pass).
     */
    public function testAnInvalidRatingIsRefusedWithoutTheEligibilityRead(): void
    {
        $this->eligibility->entitle(77, self::PRODUCT);

        try {
            $this->command->handle($this->buyer(), self::PRODUCT, 0, null, 'An invalid rating never reaches any query.');
            self::fail('The invalid rating must be refused by the entity floor.');
        } catch (\InvalidArgumentException $invalid) {
            self::assertStringContainsString('between 1 and 5', $invalid->getMessage());
        }

        self::assertSame(0, $this->eligibility->checks, 'PM4-ENG-02: the shape refusal costs ZERO eligibility reads (was: one License read before the fix).');
        self::assertSame([], $this->reviews->rows ?? [], 'No review row exists.');
    }

    public function testGuestIsRefusedBeforeAnyRead(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        $this->command->handle(new ActorContext(null, '', [], [], 'req_eng'), self::PRODUCT, 5, null, 'Guests cannot submit reviews at all.');
    }

    public function testBuyerWithoutAnActiveEntitlementIsRefused(): void
    {
        $this->expectException(ReviewNotEligible::class);

        $this->command->handle($this->buyer(), self::PRODUCT, 5, null, 'No purchase, no review policy.');
    }

    public function testEligibleBuyerSubmissionStartsPendingAndIsAudited(): void
    {
        $this->eligibility->entitle(77, self::PRODUCT);

        $reviewId = $this->command->handle(
            $this->buyer(),
            self::PRODUCT,
            4,
            'Beautiful italics',
            'The italic cut is expressive without losing rhythm.',
        );

        $stored = $this->reviews->find($reviewId);

        self::assertNotNull($stored);
        self::assertSame(ReviewStatus::PENDING, $stored->status);
        self::assertSame(77, $stored->buyerId, 'buyer id comes from the actor, never the request');
        self::assertSame(['engagement.review_submitted'], $this->audit->actions());
        self::assertSame(self::PRODUCT, $this->audit->records[0]['context']['product_id']);
    }

    public function testDuplicateSubmissionIsRefused(): void
    {
        $this->eligibility->entitle(77, self::PRODUCT);

        $this->command->handle($this->buyer(), self::PRODUCT, 4, null, 'First review of this typeface.');

        $this->expectException(DuplicateReview::class);

        $this->command->handle($this->buyer(), self::PRODUCT, 2, null, 'Second review of the same product.');
    }

    public function testAnotherBuyerMayReviewTheSameProduct(): void
    {
        $this->eligibility->entitle(77, self::PRODUCT);
        $this->eligibility->entitle(88, self::PRODUCT);

        $first  = $this->command->handle($this->buyer(77), self::PRODUCT, 5, null, 'Loving the display weights.');
        $second = $this->command->handle($this->buyer(88), self::PRODUCT, 4, null, 'Solid, if a bit wide.');

        self::assertNotSame($first, $second);
    }

    public function testConstraintRaceSurfacesAsTheDomainConflict(): void
    {
        // A concurrent insert lands AFTER the advisory pre-check but
        // BEFORE our transaction commits: the repository (mirroring the
        // UNIQUE constraint) refuses our insert and the catch path
        // re-checks the duplicate floor (ADR-0026 §4) — the buyer sees
        // the DuplicateReview domain conflict, never a driver error.
        $this->eligibility->entitle(77, self::PRODUCT);

        $racing = new class () extends InMemoryReviewRepository {
            public function insert(Review $review): Review
            {
                // The rival submission wins the UNIQUE(buyer, product)
                // slot first (its transaction commits)...
                parent::insert(Review::submit(
                    $review->productId,
                    $review->buyerId,
                    5,
                    null,
                    'Concurrent first submission wins the race.',
                ));

                // ...so our own insert loses the constraint race.
                throw new \RuntimeException('reviews insert failed (constraint or driver error).');
            }
        };

        $command = new SubmitReview($racing, $this->eligibility, $this->audit);

        $this->expectException(DuplicateReview::class);

        $command->handle($this->buyer(), self::PRODUCT, 4, null, 'Racing second submission must map to the conflict.');
    }
}
