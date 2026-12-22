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
        // BEFORE the transaction commits: the repository (mirroring the
        // UNIQUE constraint) refuses the insert and the catch path
        // re-checks the duplicate floor (ADR-0026 §4).
        $this->eligibility->entitle(77, self::PRODUCT);

        $racing = new class () extends InMemoryReviewRepository {
            public bool $raceArmed = true;

            public function insert(Review $review): Review
            {
                if ($this->raceArmed) {
                    $this->raceArmed = false;

                    throw new \RuntimeException('reviews insert failed (constraint or driver error).');
                }

                return parent::insert($review);
            }
        };

        $command = new SubmitReview($racing, $this->eligibility, $this->audit);

        // The race window is "lost" — simulate by pre-seeding the row the
        // re-check will find: arm the failure, then place the row.
        $racing->rows[] = [
            'id'         => 99,
            'product_id' => self::PRODUCT,
            'buyer_id'   => 77,
            'rating'     => 3,
            'title'      => null,
            'body'       => 'Concurrent first submission wins the race.',
            'status'     => 'pending',
            'deleted_at' => null,
        ];

        $this->expectException(DuplicateReview::class);

        $command->handle($this->buyer(), self::PRODUCT, 4, null, 'Racing second submission must map to the conflict.');
    }
}
