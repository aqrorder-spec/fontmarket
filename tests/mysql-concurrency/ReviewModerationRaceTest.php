<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Common\State\InvalidTransitionException;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ENG-01, 2026-12-28): the review
 * moderation write had NO real-database concurrency lane — the decision
 * was a guard-then-UNCONDITIONAL write whose TransitionGuard ran on the
 * stale read. This lane closes the gap on the real engine:
 *
 *   two moderators decide the SAME pending review in opposite directions
 *   (approve × reject) through the REAL ModerateReview (real repository,
 *   real audit) → exactly ONE decision lands, exactly ONE
 *   engagement.review_moderated audit row, and the stale writer answers
 *   the TYPED state-machine verdict for the committed row — never two
 *   contradictory audit rows with both moderators seeing success.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*); without it the lane
 * skips — SQLite runs are NOT MySQL concurrency evidence. The lane's RED was
 * observed LOCALLY first (the user-space MySQL 8.4.10) per the 2026-12-28
 * mandate.
 *
 * @covers PM4-ENG-01
 */
final class ReviewModerationRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testOppositeDecisionsRacingOnePendingReviewLandExactlyOneWithOneAuditRowAndTheLoserTyped(): void
    {
        [$moderatorA, $moderatorB, $reviewId] = $this->stagePendingReview();

        // Both children hold the same stale read until the peer has read too
        // (HoldingReviewRepository) — the race window is deterministic.
        $markerA = $this->marker('review-approve');
        $markerB = $this->marker('review-reject');

        $approve = $this->spawnChild('engagement-moderate', ['reviewId' => $reviewId, 'userId' => $moderatorA, 'to' => 'approved', 'ownMarker' => $markerA, 'peerMarker' => $markerB]);
        $reject  = $this->spawnChild('engagement-moderate', ['reviewId' => $reviewId, 'userId' => $moderatorB, 'to' => 'rejected', 'ownMarker' => $markerB, 'peerMarker' => $markerA]);

        $outApprove = $this->awaitChild($approve, 'approve');
        $outReject  = $this->awaitChild($reject, 'reject');

        $this->assertTrue($outApprove['ok'] === true, 'approve child failed: ' . json_encode($outApprove));
        $this->assertTrue($outReject['ok'] === true, 'reject child failed: ' . json_encode($outReject));

        $decided = array_filter([$outApprove, $outReject], static fn (array $out): bool => $out['decided'] === true);

        $this->assertCount(1, $decided, 'Exactly one decision lands; the stale writer is the typed refusal: ' . json_encode([$outApprove, $outReject]));

        $refused = array_values(array_filter([$outApprove, $outReject], static fn (array $out): bool => $out['decided'] !== true))[0];

        $this->assertTrue(($refused['raced'] ?? false) === true, 'The loser answers the typed refusal, never a raw failure: ' . json_encode($refused));
        $this->assertSame(InvalidTransitionException::class, $refused['class'] ?? null, 'The verdict is the state machine\'s, re-derived from the COMMITTED row.');

        $row = db()->table('reviews')->select('status')->where('id', $reviewId)->limit(1)->get()->getRowArray();

        $this->assertContains($row['status'], ['approved', 'rejected']);
        $this->assertSame($row['status'], array_values($decided)[0]['status'], 'The row carries the decision that landed.');

        $this->assertSame(1, db()->table('audit_logs')->where('action', 'engagement.review_moderated')->countAllResults(), 'One decision, one audit row — never two contradictory ones.');
    }

    /**
     * Two moderators (Shield 'moderator' group → engagement.reviews.moderate),
     * one buyer, and one pending review.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function stagePendingReview(): array
    {
        $now = date('Y-m-d H:i:s');

        $moderatorA = $this->insertUser('rma');
        $moderatorB = $this->insertUser('rmb');
        $creatorId  = $this->insertUser('rcc');
        $buyerId    = $this->insertUser('rcb');

        foreach ([$moderatorA, $moderatorB] as $moderatorId) {
            db()->table('auth_groups_users')->insert([
                'user_id'    => $moderatorId,
                'group'      => 'moderator',
                'created_at' => $now,
            ]);
        }

        db()->table('font_families')->insert([
            'family_name' => 'Review Race Family',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => 'review-race-' . substr(bin2hex(random_bytes(6)), 0, 12),
            'display_name'       => 'Review Race Product',
            'price_amount_minor' => 2500,
            'currency'           => 'USD',
            'status'             => 'published',
            'published_at'       => $now,
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $productId = (int) db()->insertID();

        db()->table('reviews')->insert([
            'product_id' => $productId,
            'buyer_id'   => $buyerId,
            'rating'     => 4,
            'title'      => null,
            'body'       => 'The pending review two moderators decide at once.',
            'status'     => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$moderatorA, $moderatorB, (int) db()->insertID()];
    }

    private function insertUser(string $prefix): int
    {
        // $prefix + 23 (uniqid's max) ≤ 26 chars — the Shield username
        // VARCHAR(30) width (the PM1-REM-01 r1 lesson).
        db()->table('users')->insert([
            'username' => $prefix . '-' . substr(uniqid('', true), 0, 23),
        ]);

        return (int) db()->insertID();
    }
}
