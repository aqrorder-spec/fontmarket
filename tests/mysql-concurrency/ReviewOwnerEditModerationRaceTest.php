<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Common\State\InvalidTransitionException;
use Modules\Engagement\Domain\Exceptions\InvalidReviewStatus;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ENG-01, 2026-12-28): the pre-moderation
 * bypass, on the real engine. The owner's edit and a moderator's approval
 * both ride one stale pending read:
 *
 *   before the fix both writes were unconditional — the owner's edit
 *   landing AFTER the approval left an APPROVED review carrying content no
 *   moderator ever saw (and when the moderator wrote last, the owner's edit
 *   was silently reverted);
 *
 *   now exactly ONE writer lands and the other answers the typed refusal:
 *     approval first  → the owner's edit is refused on status (the row
 *                        keeps the content the moderator saw);
 *     owner edit first → the decision is refused on CONTENT (the row stays
 *                        pending with the owner's text; nobody approves
 *                        what they did not read).
 *
 * In neither order does unseen content go live. ENV-GATED like the whole
 * lane; the RED was observed LOCALLY first (the user-space MySQL 8.4.10):
 * both children reported success.
 *
 * @covers PM4-ENG-01
 */
final class ReviewOwnerEditModerationRaceTest extends MysqlConcurrencyTestCase
{
    private const ORIGINAL_BODY = 'The pending review an owner edits while a moderator approves it.';
    private const EDITED_BODY   = 'The owner edited this review while the moderator was approving it.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testAnOwnerEditRacingAnApprovalNeverPublishesUnseenContent(): void
    {
        [$ownerId, $moderatorId, $reviewId] = $this->stagePendingReview();

        // Both children hold the same stale read (find) until the peer has
        // read too — the race window is deterministic.
        $markerEdit    = $this->marker('review-owner-edit');
        $markerApprove = $this->marker('review-owner-approve');

        $edit = $this->spawnChild('engagement-edit', ['reviewId' => $reviewId, 'userId' => $ownerId, 'body' => self::EDITED_BODY, 'ownMarker' => $markerEdit, 'peerMarker' => $markerApprove]);
        $decide = $this->spawnChild('engagement-moderate', ['reviewId' => $reviewId, 'userId' => $moderatorId, 'to' => 'approved', 'ownMarker' => $markerApprove, 'peerMarker' => $markerEdit]);

        $outEdit    = $this->awaitChild($edit, 'owner-edit');
        $outApprove = $this->awaitChild($decide, 'approve');

        $this->assertTrue($outEdit['ok'] === true, 'owner-edit child failed: ' . json_encode($outEdit));
        $this->assertTrue($outApprove['ok'] === true, 'approve child failed: ' . json_encode($outApprove));

        $landed = array_filter([$outEdit, $outApprove], static fn (array $out): bool => ($out['updated'] ?? false) === true || ($out['decided'] ?? false) === true);

        $this->assertCount(1, $landed, 'Exactly one writer lands; the other is the typed refusal — never both: ' . json_encode([$outEdit, $outApprove]));

        $refused = array_values(array_filter([$outEdit, $outApprove], static fn (array $out): bool => ($out['updated'] ?? false) !== true && ($out['decided'] ?? false) !== true))[0];

        $this->assertTrue(($refused['raced'] ?? false) === true, 'The refused writer answers typed: ' . json_encode($refused));
        $this->assertContains($refused['class'] ?? null, [InvalidReviewStatus::class, InvalidTransitionException::class]);

        $row = db()->table('reviews')->select('status, body')->where('id', $reviewId)->limit(1)->get()->getRowArray();

        if ($row['status'] === 'approved') {
            self::assertSame('engagement-edit', $refused['mode'], 'The approval landed first: the owner edit is the refused writer.');
            self::assertSame(self::ORIGINAL_BODY, $row['body'], 'An approved review carries exactly the content the moderator saw.');
        } else {
            self::assertSame('pending', $row['status'], 'The owner edit landed first: the decision is the refused writer.');
            self::assertSame('engagement-moderate', $refused['mode']);
            self::assertSame(self::EDITED_BODY, $row['body'], 'The owner edit is kept — and nobody approved what they did not read.');
        }
    }

    /**
     * One owner (the review's buyer), one moderator, one pending review.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function stagePendingReview(): array
    {
        $now = date('Y-m-d H:i:s');

        $ownerId     = $this->insertUser('roe');
        $moderatorId = $this->insertUser('rom');
        $creatorId   = $this->insertUser('roc');

        db()->table('auth_groups_users')->insert([
            'user_id'    => $moderatorId,
            'group'      => 'moderator',
            'created_at' => $now,
        ]);

        db()->table('font_families')->insert([
            'family_name' => 'Owner Edit Race Family',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => 'owner-edit-race-' . substr(bin2hex(random_bytes(6)), 0, 12),
            'display_name'       => 'Owner Edit Race Product',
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
            'buyer_id'   => $ownerId,
            'rating'     => 4,
            'title'      => null,
            'body'       => self::ORIGINAL_BODY,
            'status'     => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$ownerId, $moderatorId, (int) db()->insertID()];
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
