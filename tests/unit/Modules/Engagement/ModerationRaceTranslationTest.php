<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Engagement;

use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Common\State\InvalidTransitionException;
use Modules\Engagement\Application\Commands\ModerateReview;
use Modules\Engagement\Application\Commands\UpdateOwnReview;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Domain\Exceptions\InvalidReviewStatus;
use Tests\Support\Engagement\FixedClock;
use Tests\Support\Engagement\InMemoryReviewRepository;
use Tests\Support\Engagement\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ENG-01, 2026-12-28): what the commands
 * answer when their conditional write is refused. The repository answers
 * false; the command must re-derive the verdict from the COMMITTED row —
 * never a raw failure, never a success flash:
 *
 *   the committed status no longer allows the transition → the existing
 *     state-machine verdict (InvalidTransitionException), so the
 *     moderator learns the review was already decided;
 *   the status still allows it but the content moved → the typed
 *     "changed since it was loaded" refusal, so the moderator re-reads;
 *   the owner's edit/delete on a review that left pending → the typed
 *     refusal (the controller already maps InvalidReviewStatus).
 *
 * Nothing is audited by the refused writer. The stale read is modelled by
 * a repository whose find() answers the pre-race entity while its stored
 * row has moved on.
 *
 * @covers PM4-ENG-01
 */
final class ModerationRaceTranslationTest extends TestCase
{
    public function testTheStaleModeratorIsAnsweredTheStateMachineVerdictForTheCommittedRow(): void
    {
        $reviews = new StaleReadReviewRepository();
        $reviews->rows[] = self::row();
        $reviews->staleFind = Review::fromRow($reviews->rows[0]);

        // The other moderator's REJECT committed after this moderator read.
        $reviews->rows[0]['status'] = 'rejected';

        $audit   = new SpyAuditWriter();
        $command = new ModerateReview($reviews, $audit, new FixedClock());

        try {
            $command->handle(self::moderator(), 1, ReviewStatus::APPROVED, '');
            self::fail('A stale approval must be refused.');
        } catch (InvalidTransitionException $verdict) {
            self::assertStringContainsString('rejected', $verdict->getMessage(), 'The verdict names the COMMITTED status, not the stale one.');
        }

        self::assertSame([], $audit->actions(), 'The refused decision is never audited.');
    }

    public function testAModeratorDecidingOnEditedContentIsAskedToReviewItAgain(): void
    {
        $reviews = new StaleReadReviewRepository();
        $reviews->rows[] = self::row();
        $reviews->staleFind = Review::fromRow($reviews->rows[0]);

        // The owner's edit landed after the moderator read; the status is
        // still pending, so only the content can refuse the decision.
        $reviews->rows[0]['body'] = 'Edited under the pending decision.';

        $audit   = new SpyAuditWriter();
        $command = new ModerateReview($reviews, $audit, new FixedClock());

        try {
            $command->handle(self::moderator(), 1, ReviewStatus::APPROVED, '');
            self::fail('A decision on changed content must be refused.');
        } catch (InvalidReviewStatus $refusal) {
            self::assertSame(InvalidReviewStatus::concurrentlyModified(1, 'pending')->getMessage(), $refusal->getMessage());
        }

        self::assertSame([], $audit->actions());
    }

    public function testTheStaleOwnerEditIsRefusedTyped(): void
    {
        $reviews = new StaleReadReviewRepository();
        $reviews->rows[] = self::row();
        $reviews->staleFind = Review::fromRow($reviews->rows[0]);

        // The approval committed after the owner read.
        $reviews->rows[0]['status'] = 'approved';

        $audit   = new SpyAuditWriter();
        $command = new UpdateOwnReview($reviews, $audit);

        try {
            $command->handle(self::owner(), 1, 5, 'Edited', 'Edited after the approval was recorded.');
            self::fail('An owner edit after the approval must be refused.');
        } catch (InvalidReviewStatus $refusal) {
            self::assertSame(InvalidReviewStatus::concurrentlyModified(1, 'pending')->getMessage(), $refusal->getMessage());
        }

        self::assertSame([], $audit->actions());
        self::assertSame('Fixture review body long enough for the minimum.', $reviews->rows[0]['body'], 'Nothing was written.');
    }

    private static function moderator(): ActorContext
    {
        return new ActorContext(900, 'mod@example.test', ['moderator'], [Permissions::ENGAGEMENT_REVIEWS_MODERATE], 'req_eng_race');
    }

    private static function owner(): ActorContext
    {
        return new ActorContext(42, 'owner@example.test', ['buyer'], [], 'req_eng_race');
    }

    /** @return array<string, mixed> */
    private static function row(): array
    {
        return [
            'id'         => 1,
            'product_id' => 7,
            'buyer_id'   => 42,
            'rating'     => 4,
            'title'      => null,
            'body'       => 'Fixture review body long enough for the minimum.',
            'status'     => 'pending',
            'created_at' => '2026-12-28 12:00:00',
            'updated_at' => '2026-12-28 12:00:00',
        ];
    }
}

/**
 * The in-memory repository with ONE stale read: the FIRST find() answers the
 * entity captured before the race; every later read (the command's
 * re-derivation) sees the committed row.
 */
final class StaleReadReviewRepository extends InMemoryReviewRepository
{
    public ?Review $staleFind = null;

    public function find(int $reviewId): ?Review
    {
        if ($this->staleFind !== null) {
            $stale            = $this->staleFind;
            $this->staleFind  = null;

            return $stale;
        }

        return parent::find($reviewId);
    }
}
