<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * MySQL 8.4 payout-reservation concurrency evidence (F-05, financial P0
 * wave): requests serialize on the creator's (creator_id, currency)
 * ledger-account anchor and the available amount (ledger payable minus
 * ACTIVE reservations) is computed INSIDE the boundary — executed
 * against the REAL migrated MySQL schema with INDEPENDENT child
 * processes (one CI4 boot + one MySQL connection each) driving the REAL
 * RequestPayout command, never mocks, never SQLite.
 *
 * Scenarios:
 *
 *   P1  two concurrent payout requests for the same (creator, currency)
 *       whose combined total exceeds the payable (6000 + 6000 > 9000):
 *       exactly ONE is accepted and reserved; the other is refused
 *       inside the serialized boundary — over-reservation is impossible
 *       under concurrency;
 *
 *   P2  requests for DIFFERENT currency pairs never consume one
 *       another's balance (the anchor + the reservations are per pair).
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers FIN-004 F-05
 */
final class PayoutConcurrencyTest extends MysqlConcurrencyTestCase
{
    private const USD_PAYABLE = 9000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // P1 — over-reserving concurrent requests: exactly one wins
    // ----------------------------------------------------------------

    public function testTwoConcurrentOverReservingPayoutRequestsAcceptExactlyOne(): void
    {
        $creatorId = $this->stageCreatorWithUsdPayable(self::USD_PAYABLE);

        $a = $this->spawnChild('payout-request', ['creatorId' => $creatorId, 'amountMinor' => 6000]);
        $b = $this->spawnChild('payout-request', ['creatorId' => $creatorId, 'amountMinor' => 6000]);

        $outA = $this->awaitChild($a, 'P1 payout A');
        $outB = $this->awaitChild($b, 'P1 payout B');

        $this->assertTrue($outA['ok'] === true, 'P1 payout A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'P1 payout B failed: ' . json_encode($outB));

        $statuses = [$outA['status'], $outB['status']];
        sort($statuses);

        $this->assertSame(['refused', 'requested'], $statuses, 'Exactly one request is accepted; the other refused.');

        // The persisted invariant: active reservations never exceed the
        // ledger-derived payable.
        $reserved = $this->activeReservedMinor($creatorId, 'USD');

        $this->assertSame(6000, $reserved);
        $this->assertLessThanOrEqual(self::USD_PAYABLE, $reserved, 'Reservations never over-reserve the payable balance.');
    }

    // ----------------------------------------------------------------
    // P2 — different currency pairs are isolated
    // ----------------------------------------------------------------

    public function testConcurrentRequestsForDifferentCurrenciesNeverBlockEachOther(): void
    {
        $creatorId = $this->stageCreatorWithUsdPayable(self::USD_PAYABLE);
        $this->stageCreatorIdrPayable($creatorId, 4000);

        $usd = $this->spawnChild('payout-request', ['creatorId' => $creatorId, 'amountMinor' => 6000, 'currency' => 'USD']);
        $idr = $this->spawnChild('payout-request', ['creatorId' => $creatorId, 'amountMinor' => 4000, 'currency' => 'IDR']);

        $outUsd = $this->awaitChild($usd, 'P2 payout USD');
        $outIdr = $this->awaitChild($idr, 'P2 payout IDR');

        $this->assertSame('requested', $outUsd['status'], 'P2 payout USD: ' . json_encode($outUsd));
        $this->assertSame('requested', $outIdr['status'], 'P2 payout IDR: ' . json_encode($outIdr));

        $this->assertSame(6000, $this->activeReservedMinor($creatorId, 'USD'));
        $this->assertSame(4000, $this->activeReservedMinor($creatorId, 'IDR'));
    }

    // ----------------------------------------------------------------
    // Staging
    // ----------------------------------------------------------------

    private function stageCreatorWithUsdPayable(int $payable): int
    {
        db()->table('users')->insert([
            'username' => 'conc-' . substr(uniqid('', true), 0, 25),
        ]);

        $creatorId = (int) db()->insertID();

        $this->seedPayable($creatorId, 'USD', $payable);

        return $creatorId;
    }

    private function stageCreatorIdrPayable(int $creatorId, int $payable): void
    {
        $this->seedPayable($creatorId, 'IDR', $payable);
    }

    private function seedPayable(int $creatorId, string $currency, int $payable): void
    {
        db()->table('ledger_accounts')->insert([
            'owner_type'  => 'creator',
            'creator_id'  => $creatorId,
            'currency'    => $currency,
            'account_key'  => 'creator:' . $creatorId . ':' . $currency,
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
        $accountId = (int) db()->insertID();

        db()->table('ledger_transactions')->insert([
            'txn_ref'    => 'LT-PAYSEED-' . $currency . '-' . $creatorId,
            'kind'       => 'order_settlement',
            'currency'   => $currency,
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
        $txnId = (int) db()->insertID();

        db()->table('ledger_entries')->insert([
            'ledger_transaction_id' => $txnId,
            'ledger_account_id'     => $accountId,
            'direction'             => 'credit',
            'category'              => 'gross_sales',
            'amount_minor'          => $payable,
            'currency'              => $currency,
            'created_at'            => date('Y-m-d H:i:s'),
        ]);
    }

    private function activeReservedMinor(int $creatorId, string $currency): int
    {
        $row = db()->table('payout_requests')
            ->select('COALESCE(SUM(amount_minor), 0) AS reserved')
            ->where('creator_id', $creatorId)
            ->where('currency', $currency)
            ->whereIn('status', ['requested', 'approved'])
            ->get()
            ->getRowArray();

        return (int) ($row['reserved'] ?? 0);
    }
}
