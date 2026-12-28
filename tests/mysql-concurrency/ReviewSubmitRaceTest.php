<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Modules\Engagement\Domain\Exceptions\DuplicateReview;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-COV-01 e, 2026-12-28): the first
 * real-engine race lane for reviews UNIQUE(buyer_id, product_id). The
 * command's race translation was proven only by an in-memory simulation
 * (SubmitReviewTest) — the SILENT arm of the default posture (insertID 0,
 * flagged transStatus) is provable only on the real engine (the PM3-CAT-02
 * lesson). Two SubmitReview for ONE (buyer, product) pass the advisory
 * pre-check together (the hold sits on findByBuyerProduct's FREE answer)
 * → exactly one row, one engagement.review_submitted audit row, and the
 * loser answers the typed DuplicateReview.
 *
 * Eligibility rides the lane's fake: the race under test is the UNIQUE
 * anchor, not the License seam (which has its own lanes). ENV-GATED like
 * the whole lane.
 *
 * @covers PM4-COV-01
 */
final class ReviewSubmitRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoRacingSubmissionsForOneBuyerProductLandOneRowAndTheLoserIsTyped(): void
    {
        [$buyerId, $productId] = $this->stageBuyerAndProduct();

        $markerA = $this->marker('review-submit-a');
        $markerB = $this->marker('review-submit-b');

        $first  = $this->spawnChild('engagement-submit-review', ['productId' => $productId, 'userId' => $buyerId, 'ownMarker' => $markerA, 'peerMarker' => $markerB]);
        $second = $this->spawnChild('engagement-submit-review', ['productId' => $productId, 'userId' => $buyerId, 'ownMarker' => $markerB, 'peerMarker' => $markerA]);

        $outFirst  = $this->awaitChild($first, 'first');
        $outSecond = $this->awaitChild($second, 'second');

        $this->assertTrue($outFirst['ok'] === true, 'first child failed: ' . json_encode($outFirst));
        $this->assertTrue($outSecond['ok'] === true, 'second child failed: ' . json_encode($outSecond));

        $submitted = array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['submitted'] === true);

        $this->assertCount(1, $submitted, 'Exactly one submission lands; the loser is the typed refusal: ' . json_encode([$outFirst, $outSecond]));

        $refused = array_values(array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['submitted'] !== true))[0];

        $this->assertTrue(($refused['raced'] ?? false) === true, 'The loser answers the typed refusal, never a raw 1062 nor a phantom id: ' . json_encode($refused));
        $this->assertSame(DuplicateReview::class, $refused['class'] ?? null);

        $this->assertSame(1, $this->countRows('reviews', ['buyer_id' => $buyerId, 'product_id' => $productId]), 'The UNIQUE anchor holds: one row.');
        $this->assertSame(1, db()->table('audit_logs')->where('action', 'engagement.review_submitted')->countAllResults(), 'One audit row for the one landed submission.');
    }

    /**
     * @return array{0: int buyer, 1: int product}
     */
    private function stageBuyerAndProduct(): array
    {
        $now = date('Y-m-d H:i:s');

        $buyerId    = $this->insertUser('rsb');
        $creatorId  = $this->insertUser('rsc');

        db()->table('font_families')->insert([
            'family_name' => 'Submit Race Family',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => 'submit-race-' . substr(bin2hex(random_bytes(6)), 0, 12),
            'display_name'       => 'Submit Race Product',
            'price_amount_minor' => 2500,
            'currency'           => 'USD',
            'status'             => 'published',
            'published_at'       => $now,
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);

        return [$buyerId, (int) db()->insertID()];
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
