<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Engagement;

use InvalidArgumentException;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Domain\Exceptions\InvalidReviewStatus;
use Tests\Support\TestCase;

/**
 * Review entity invariants (PRD §6.11; ADR-0026): rating 1..5 whole
 * stars, bounded content, ownership immutability across every
 * transition, the pending-only edit window, TransitionGuard-validated
 * moderation with the reason floor for reject/suspend, soft delete
 * that never erases the row, and the public visibility predicate.
 *
 * @covers ENG-001 ENG-002
 */
final class ReviewEntityTest extends TestCase
{
    private const PRODUCT = 501;
    private const BUYER   = 77;

    public function testSubmitStartsPendingAndNotVisible(): void
    {
        $review = Review::submit(self::PRODUCT, self::BUYER, 4, 'Great kerning', 'The kerning pairs are excellent overall.');

        self::assertSame(ReviewStatus::PENDING, $review->status);
        self::assertFalse($review->isVisible());
        self::assertTrue($review->isOwnedBy(self::BUYER));
        self::assertFalse($review->isOwnedBy(78));
    }

    public function testRatingOutsideTheScaleIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Review::submit(self::PRODUCT, self::BUYER, 0, null, 'Zero stars is not a rating value.');
    }

    public function testRatingAboveFiveIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Review::submit(self::PRODUCT, self::BUYER, 6, null, 'Six stars exceed the approved scale.');
    }

    public function testBodyBelowTheMinimumLengthIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Review::submit(self::PRODUCT, self::BUYER, 3, null, 'too short');
    }

    public function testPendingReviewIsOwnerEditable(): void
    {
        $review = Review::submit(self::PRODUCT, self::BUYER, 3, null, 'Solid typeface for body text.');

        $updated = $review->updateContent(4, 'Actually very solid', 'Solid typeface for long body text runs.');

        self::assertSame(4, $updated->rating);
        self::assertSame('Actually very solid', $updated->title);
        self::assertSame(self::PRODUCT, $updated->productId, 'product id is immutable');
        self::assertSame(self::BUYER, $updated->buyerId, 'buyer id is immutable');
        self::assertSame(ReviewStatus::PENDING, $updated->status, 'moderation state is immutable');
    }

    public function testApprovedReviewIsOutsideTheEditWindow(): void
    {
        $approved = Review::fromRow([
            'id'         => 1,
            'product_id' => self::PRODUCT,
            'buyer_id'   => self::BUYER,
            'rating'     => 5,
            'title'      => null,
            'body'       => 'Published review body long enough.',
            'status'     => 'approved',
        ]);

        $this->expectException(InvalidReviewStatus::class);

        $approved->updateContent(4, null, 'Editing a published review must be refused.');
    }

    public function testModerationApproveMakesTheReviewVisible(): void
    {
        $review = Review::submit(self::PRODUCT, self::BUYER, 5, null, 'Fantastic display face for posters.');

        $approved = $review->moderate(ReviewStatus::APPROVED, '', 9, '2026-12-23 12:00:00');

        self::assertSame(ReviewStatus::APPROVED, $approved->status);
        self::assertTrue($approved->isVisible());
        self::assertSame(9, $approved->moderatedBy);
        self::assertSame('2026-12-23 12:00:00', $approved->moderatedAt);
    }

    public function testRejectionRequiresAndKeepsAReason(): void
    {
        $review = Review::submit(self::PRODUCT, self::BUYER, 1, null, 'This font renders poorly for me.');

        $this->expectException(InvalidArgumentException::class);
        $review->moderate(ReviewStatus::REJECTED, '   ', 9, '2026-12-23 12:00:00');
    }

    public function testSuspensionHidesAnApprovedReviewWithReason(): void
    {
        $approved = Review::fromRow([
            'id'         => 2,
            'product_id' => self::PRODUCT,
            'buyer_id'   => self::BUYER,
            'rating'     => 5,
            'title'      => null,
            'body'       => 'Published review body long enough.',
            'status'     => 'approved',
        ]);

        $suspended = $approved->moderate(ReviewStatus::SUSPENDED, 'Fake endorsement pattern', 9, '2026-12-23 12:30:00');

        self::assertSame(ReviewStatus::SUSPENDED, $suspended->status);
        self::assertFalse($suspended->isVisible());
        self::assertSame('Fake endorsement pattern', $suspended->moderationReason);
    }

    public function testIllegalTransitionIsRefusedByTheGuard(): void
    {
        $pending = Review::submit(self::PRODUCT, self::BUYER, 3, null, 'Neutral review of a neutral font.');

        // pending -> suspended is not in the MAP.
        $this->expectException(\Common\State\InvalidTransitionException::class);

        $pending->moderate(ReviewStatus::SUSPENDED, 'reason', 9, '2026-12-23 12:00:00');
    }

    public function testSoftDeleteHidesWithoutErasingTheRecord(): void
    {
        $approved = Review::fromRow([
            'id'         => 3,
            'product_id' => self::PRODUCT,
            'buyer_id'   => self::BUYER,
            'rating'     => 4,
            'title'      => null,
            'body'       => 'Published review body long enough.',
            'status'     => 'approved',
        ]);

        $deleted = $approved->softDelete('2026-12-23 13:00:00');

        self::assertSame('2026-12-23 13:00:00', $deleted->deletedAt);
        self::assertFalse($deleted->isVisible());
        self::assertSame(ReviewStatus::APPROVED, $deleted->status, 'the moderation evidence row survives');
        self::assertSame(self::BUYER, $deleted->buyerId);
    }

    public function testDoubleSoftDeleteIsRefused(): void
    {
        $approved = Review::fromRow([
            'id'         => 4,
            'product_id' => self::PRODUCT,
            'buyer_id'   => self::BUYER,
            'rating'     => 4,
            'title'      => null,
            'body'       => 'Published review body long enough.',
            'status'     => 'approved',
        ]);

        $deleted = $approved->softDelete('2026-12-23 13:00:00');

        $this->expectException(InvalidArgumentException::class);

        $deleted->softDelete('2026-12-23 13:05:00');
    }
}
