<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Modules\Creator\Domain\Exceptions\DuplicatePayoutProfile;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM-RIDER-03 (PM-AUD-05 PM5-CRE-04(a), 2027-01-01): the payout-profile
 * select-then-upsert race on the REAL engine — the sweep's A7.
 *
 * `CreatorPayoutProfileRepository::save` reads "no existing row", then
 * inserts: two connections released together (the startGate, the
 * creator-submit lane's coordinator) both pass the advisory pre-read
 * and both insert. UNIQUE(user_id) leaves exactly one row; the loser
 * answers the TYPED DuplicatePayoutProfile (the CRE-01 classification
 * arms — the thrown DatabaseException through
 * UniqueKeyViolation::onTable, verified by the repository's own
 * re-read), never a raw 1062 nor a framework 500.
 *
 * ENV-GATED like the whole lane family.
 *
 * @covers PM5-CRE-04
 */
final class CreatorPayoutProfileSaveRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoRacingSavesForOneUserLandOneRowAndTheLoserIsTyped(): void
    {
        $userId = $this->insertUser('psr');

        $gate = $this->marker('payout-save-gate');
        @unlink($gate);

        $first  = $this->spawnChild('creator-save-payout', ['userId' => $userId, 'startGate' => $gate]);
        $second = $this->spawnChild('creator-save-payout', ['userId' => $userId, 'startGate' => $gate]);

        // The start gate: both children hold at the barrier until the
        // parent releases them together (the creator-submit lane's
        // coordinator).
        touch($gate);

        $outFirst  = $this->awaitChild($first, 'first');
        $outSecond = $this->awaitChild($second, 'second');

        $this->assertTrue($outFirst['ok'] === true, 'first child failed: ' . json_encode($outFirst));
        $this->assertTrue($outSecond['ok'] === true, 'second child failed: ' . json_encode($outSecond));

        $stored = array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['stored'] === true);

        $this->assertCount(1, $stored, 'Exactly one save lands; the loser is the typed refusal: ' . json_encode([$outFirst, $outSecond]));

        $refused = array_values(array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['stored'] !== true))[0];

        $this->assertTrue(($refused['raced'] ?? false) === true, 'The loser answers the typed refusal, never a raw 1062 nor a 500: ' . json_encode($refused));
        $this->assertSame(DuplicatePayoutProfile::class, $refused['class'] ?? null);

        $this->assertSame(1, $this->countRows('creator_payout_profiles', ['user_id' => $userId]), 'The UNIQUE anchor holds: one row.');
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
