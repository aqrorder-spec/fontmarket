<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Modules\Engagement\Domain\Exceptions\DuplicateReviewReport;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM-RIDER-03 (PM-AUD-04 PM4-COV-01 f, 2027-01-01): the real-engine race
 * lane for review_reports UNIQUE(review_id, reporter_id) — the
 * ReviewSubmitRaceTest instrument. Two ReportReview for ONE
 * (review, reporter) pass the advisory pre-check together (the hold
 * sits on findByReviewReporter's FREE answer) → exactly one report row,
 * one engagement.review_reported audit row, and the loser answers the
 * typed DuplicateReviewReport.
 *
 * ENV-GATED like the whole lane family.
 *
 * @covers PM4-COV-01
 */
final class ReviewReportRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoRacingReportsForOneReviewReporterLandOneRowAndTheLoserIsTyped(): void
    {
        [$reviewId] = $this->stageReportableReview();

        $markerA = $this->marker('report-race-a');
        $markerB = $this->marker('report-race-b');

        $first  = $this->spawnChild('engagement-report-review', ['reviewId' => $reviewId, 'userId' => 50010, 'ownMarker' => $markerA, 'peerMarker' => $markerB]);
        $second = $this->spawnChild('engagement-report-review', ['reviewId' => $reviewId, 'userId' => 50010, 'ownMarker' => $markerB, 'peerMarker' => $markerA]);

        $outFirst  = $this->awaitChild($first, 'first');
        $outSecond = $this->awaitChild($second, 'second');

        $this->assertTrue($outFirst['ok'] === true, 'first child failed: ' . json_encode($outFirst));
        $this->assertTrue($outSecond['ok'] === true, 'second child failed: ' . json_encode($outSecond));

        $reported = array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['reported'] === true);

        $this->assertCount(1, $reported, 'Exactly one report lands; the loser is the typed refusal: ' . json_encode([$outFirst, $outSecond]));

        $refused = array_values(array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['reported'] !== true))[0];

        $this->assertTrue(($refused['raced'] ?? false) === true, 'The loser answers the typed refusal, never a raw 1062 nor a phantom id: ' . json_encode($refused));
        $this->assertSame(DuplicateReviewReport::class, $refused['class'] ?? null);

        $this->assertSame(1, $this->countRows('review_reports', ['review_id' => $reviewId, 'reporter_id' => 50010]), 'The UNIQUE anchor holds: one report row.');
        $this->assertSame(1, db()->table('audit_logs')->where('action', 'engagement.review_reported')->countAllResults(), 'One audit row for the one landed report.');
    }

    /**
     * One publicly visible (approved) review by a distinct buyer on a
     * published product — the reportable surface.
     *
     * @return list{int} [reviewId]
     */
    private function stageReportableReview(): array
    {
        $now = date('Y-m-d H:i:s');

        $authorId  = $this->insertUser('rra');
        $creatorId = $this->insertUser('rrc');

        db()->table('font_families')->insert([
            'family_name' => 'Report Race Family',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => 'report-race-' . substr(bin2hex(random_bytes(6)), 0, 12),
            'display_name'       => 'Report Race Product',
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
            'buyer_id'   => $authorId,
            'rating'     => 4,
            'title'      => 'Reportable',
            'body'       => 'A publicly visible review two racing reporters flag at once.',
            'status'     => 'approved',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // The reporter principal (the children resolve it by id).
        db()->table('users')->insert([
            'id'       => 50010,
            'username' => 'rr-reporter-0000000000000001',
        ]);

        return [(int) db()->table('reviews')->select('id')->where('buyer_id', $authorId)->where('product_id', $productId)->limit(1)->get()->getRowArray()['id']];
    }

    /**
     * $prefix + 23 (uniqid's max) ≤ 26 chars — the Shield username
     * VARCHAR(30) width (the PM1-REM-01 r1 lesson).
     */
    private function insertUser(string $prefix): int
    {
        db()->table('users')->insert([
            'username' => $prefix . '-' . substr(uniqid('', true), 0, 23),
        ]);

        return (int) db()->insertID();
    }
}
