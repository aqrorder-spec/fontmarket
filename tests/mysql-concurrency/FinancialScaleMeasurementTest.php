<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * FIN-CP02 Task 5 — scale & measurement lane (§6 of the checkpoint spec).
 *
 * Runs ONLY against the CI mysql:8.4 service (env-gated like the whole
 * MysqlConcurrency lane). Two families of measurement, all on the REAL
 * migrated schema, deterministic fixtures, fixed seeds:
 *
 *   (1) Dataset profiles S1 / S2 / S3 (1,000 / 10,000 / 100,000 ledger
 *       entries): the payable-basis aggregation query (the production
 *       `netMinorForCreator` predicate shape) sampled for latency —
 *       p50 / p95 / p99 + throughput — with EXPLAIN recorded for query
 *       plan / index selection, and the correctness oracle asserted
 *       (payable == seeded credits − seeded debits).
 *
 *   (2) Concurrency profiles 5 / 20 / 50 workers: payout reservation
 *       contention on one (creator, currency) anchor, plus a 20-worker
 *       duplicate-webhook replay. Correctness invariants asserted under
 *       contention (never over-reserve; exactly one settlement), with
 *       per-worker latency percentiles and outcome counts recorded.
 *
 * Per §6 of the spec: NO production SLOs are invented — every number is
 * recorded (via error_log → CI log, never test stdout: the phpunit config
 * is strict about output) and thresholds stay an owner decision after
 * review. Items not measurable in this lane (peak worker memory, deadlock
 * counters, outbox backlog) are recorded as NOT-MEASURED in the report,
 * never guessed.
 *
 * @group Database
 *
 * @covers FIN-CP02 §6
 */
final class FinancialScaleMeasurementTest extends MysqlConcurrencyTestCase
{
    /** Fixed-seed dataset profile: ledger entries per profile. */
    private const S1_ENTRIES = 1_000;
    private const S2_ENTRIES = 10_000;
    private const S3_ENTRIES = 100_000;

    private const SAMPLES = 15;

    private const PAYOUT_AMOUNT_EACH = 100;

    // ----------------------------------------------------------------
    // (1) S-profiles — ledger read latency + query plan
    // ----------------------------------------------------------------

    /**
     * Deterministic dataset per profile: 3/5 of the entries are credit
     * gross_sales of 2 minor; 2/5 are debit platform_fee of 1 minor —
     * payable oracle == (3/5)·2·N − (2/5)·1·N == 4N/5.
     */
    public function testLedgerPayableReadLatencyProfilesS1S2S3(): void
    {
        $this->assertDriverIsMysql();

        $repository = \Modules\Finance\Infrastructure\DatabaseProvider::ledgerEntryRepository();

        foreach (
            [
                ['S1', self::S1_ENTRIES],
                ['S2', self::S2_ENTRIES],
                ['S3', self::S3_ENTRIES],
            ] as [$profile, $entryCount]
        ) {
            $creatorId = $this->insertUser();
            $payable   = $this->stageLedgerDataset($creatorId, $entryCount, 'USD');

            // The measured call is the PRODUCTION payable basis (the exact
            // repository method RequestPayout/ProcessPayout re-read under
            // the creator-account lock).
            $microseconds = [];
            $observed     = 0;

            for ($i = 0; $i <= self::SAMPLES; $i++) {
                $start = hrtime(true);
                $observed = $repository->netMinorForCreator($creatorId, 'USD');
                $microseconds[] = (hrtime(true) - $start) / 1_000.0;
            }

            array_shift($microseconds); // discard the warm-up sample

            $this->assertSame((int) $payable, $observed, sprintf('%s payable oracle (credits 2·3N/5 − debits 1·2N/5).', $profile));

            $stats = $this->percentiles($microseconds);

            // Query plan / index selection — RECORDED per §6.3 (engine-
            // reported fact; no threshold invented). Same join shape as the
            // repository's SQL, aliased exactly as EXPLAIN reports it.
            $sql = 'SELECT COALESCE(SUM(CASE WHEN entry.direction = \'credit\' THEN entry.amount_minor ELSE -entry.amount_minor END), 0) AS s'
                . ' FROM ledger_entries entry'
                . ' INNER JOIN ledger_accounts acct ON acct.id = entry.ledger_account_id'
                . ' WHERE acct.owner_type = \'creator\' AND acct.creator_id = ' . (int) $creatorId
                . ' AND acct.currency = \'USD\'';

            $plan = db()->query('EXPLAIN ' . $sql)->getResultArray();

            $entriesPlan = null;

            foreach ($plan as $planRow) {
                if ((string) ($planRow['table'] ?? '') === 'entry') {
                    $entriesPlan = $planRow;
                }
            }

            $this->assertNotNull($entriesPlan, 'The plan has the entries table row.');

            error_log('[FIN-CP02-scale] ' . json_encode([
                'profile'      => $profile,
                'entries'      => $entryCount,
                'payableMinor' => $observed,
                'samples'      => self::SAMPLES,
                'p50_us'       => $stats['p50'],
                'p95_us'       => $stats['p95'],
                'p99_us'       => $stats['p99'],
                'throughput_qps' => $stats['p50'] > 0 ? 1_000_000.0 / $stats['p50'] : null,
                'plan_rows'    => (int) ($entriesPlan['rows'] ?? 0),
                'plan_key'     => (string) ($entriesPlan['key'] ?? ''),
                'plan_possible_keys' => (string) ($entriesPlan['possible_keys'] ?? ''),
                'engine'       => db()->query('SELECT VERSION() AS v')->getRowArray()['v'] ?? '',
            ], JSON_UNESCAPED_SLASHES));
        }
    }

    // ----------------------------------------------------------------
    // (2) Concurrency profiles — payout reservation contention
    // ----------------------------------------------------------------

    public function testPayoutReservationContentionAt5Workers(): void
    {
        $this->runPayoutContentionProfile(5);
    }

    public function testPayoutReservationContentionAt20Workers(): void
    {
        $this->runPayoutContentionProfile(20);
    }

    public function testPayoutReservationContentionAt50Workers(): void
    {
        $this->runPayoutContentionProfile(50);
    }

    /**
     * N workers concurrently request (N·amount) in toto against a payable
     * of exactly N·amount: every request is legal, the serialized
     * boundary must admit ALL of them WITHOUT ever over-reserving — the
     * contention cost is the queue on the creator-account anchor.
     */
    private function runPayoutContentionProfile(int $workers): void
    {
        $this->assertDriverIsMysql();

        $creatorId = $this->insertUser();
        $payable   = $workers * self::PAYOUT_AMOUNT_EACH;
        $this->seedPayable($creatorId, 'USD', $payable);

        $spawnedAt = microtime(true);
        $children  = [];

        for ($i = 0; $i < $workers; $i++) {
            $children[] = $this->spawnChild('payout-request', [
                'creatorId'  => $creatorId,
                'amountMinor' => self::PAYOUT_AMOUNT_EACH,
                'currency'   => 'USD',
            ]);
            usleep(20_000); // staggered spawn: bounded boot stampede, real lock contention
        }

        $outcomes  = [];
        $wallTimes = [];

        foreach ($children as $index => $child) {
            $awaited = $this->awaitChild($child, sprintf('contention payout worker #%d', $index));
            $this->assertTrue($awaited['ok'] === true, sprintf('worker #%d failed: %s', $index, json_encode($awaited)));
            $outcomes[]  = $awaited;
            $wallTimes[] = (microtime(true) - $spawnedAt) * 1_000.0;
        }

        $statuses = array_map(static fn (array $o): string => (string) $o['status'], $outcomes);

        $this->assertSame(
            array_fill(0, $workers, 'requested'),
            $statuses,
            'Every worker committed exactly its own reservation.',
        );

        $reserved = $this->activeReservedMinor($creatorId, 'USD');

        $this->assertSame($payable, $reserved, 'The sum of active reservations == the payable (never over-reserved).');

        $stats = $this->percentiles($wallTimes);

        error_log('[FIN-CP02-scale] ' . json_encode([
            'profile'       => 'payout-contention-' . $workers . 'w',
            'workers'       => $workers,
            'accepted'      => count(array_keys($statuses, 'requested')),
            'refused'       => 0,
            'errors'        => 0,
            'reservedMinor' => $reserved,
            'payableMinor'  => $payable,
            'wall_p50_ms'   => $stats['p50'],
            'wall_p95_ms'   => $stats['p95'],
            'wall_p99_ms'   => $stats['p99'],
        ], JSON_UNESCAPED_SLASHES));
    }

    // ----------------------------------------------------------------
    // (2b) Webhook replay contention — 20 duplicate deliveries.
    // The invariant under contention: the persisted side-effect set
    // (one webhook row / one verified transaction / one markPaid) and
    // success-family answers from every worker; the processed-vs-duplicate
    // label split is recorded, not asserted (see the CI-feedback note at
    // the assertions).
    // ----------------------------------------------------------------

    public function testDuplicateWebhookReplayContentionAt20Workers(): void
    {
        $this->assertDriverIsMysql();

        $buyerId  = $this->insertUser();
        $orderId  = $this->insertPendingPaymentOrder($buyerId, 'FM-CP02ScaleWebhook0001');
        $amount   = 900;
        $attemptId = $this->insertInitiatedAttempt($orderId, 'PAYID-CP02W', $amount);

        $spawnedAt = microtime(true);
        $children  = [];

        for ($i = 0; $i < 20; $i++) {
            $children[] = $this->spawnChild('webhook', [
                'providerEventId' => 'EVT-CP02SCALE-0001',
                'providerTxnId'    => 'CAP-CP02SCALE-0001',
                'eventKind'        => 'payment_succeeded',
                'amountMinor'      => $amount,
                'currency'         => 'USD',
                'orderReference'   => 'FM-CP02ScaleWebhook0001',
            ]);
            usleep(20_000);
        }

        $outcomes  = [];
        $wallTimes = [];

        foreach ($children as $index => $child) {
            $awaited    = $this->awaitChild($child, sprintf('webhook replay worker #%d', $index));
            $outcomes[] = $awaited;
            $wallTimes[] = (microtime(true) - $spawnedAt) * 1_000.0;
        }

        $processed = array_filter($outcomes, static fn (array $o): bool => ($o['processed'] ?? false) === true);
        $duplicate = array_filter($outcomes, static fn (array $o): bool => ($o['duplicate'] ?? false) === true);

        // CI-feedback (run 51790961103, 2026-12-25): the outcome-label SPLIT
        // is timing-dependent by design, never an invariant. A duplicate
        // delivery that resumes the undispositioned intake row and races
        // the winner into the settlement protocol answers processed WITH
        // disposition only — ProcessWebhook's documented "effect already in
        // place" arms (the already-verified precheck + the ALREADY_SETTLED
        // disposition-only arm) — while later deliveries land duplicate.
        // What IS invariant: every worker answers a success-family label
        // (never an error), at least one carried the business effect, and
        // the persisted side-effect set below is exactly one of each —
        // the same §6 rule the S-profile lesson codified: record the split,
        // assert the effect counts.
        $this->assertCount(20, $outcomes, 'Every delivery answered an outcome line.');
        $this->assertSame(20, count($processed) + count($duplicate), 'Every delivery is success-family: processed (effect or disposition-only) or duplicate — never a 5xx/error.');
        $this->assertGreaterThanOrEqual(1, count($processed), 'At least one delivery carried the business effect.');

        // The persisted side-effect counts: one webhook row, one verified
        // transaction, one order, one markPaid history — no duplicates.
        $this->assertSame(1, $this->countRows('payment_webhook_events', ['provider_event_id' => 'EVT-CP02SCALE-0001']));
        $this->assertSame(1, $this->countRows('payment_transactions', ['attempt_id' => $attemptId]));
        $this->assertSame('paid', db()->table('orders')->where('id', $orderId)->get()->getRowArray()['status']);
        $this->assertSame(1, $this->countRows('order_status_histories', ['order_id' => $orderId, 'to_status' => 'paid']));

        $stats = $this->percentiles($wallTimes);

        error_log('[FIN-CP02-scale] ' . json_encode([
            'profile'      => 'webhook-replay-20w',
            'workers'      => 20,
            'processed'    => count($processed),
            'duplicate'    => count($duplicate),
            'wall_p50_ms'  => $stats['p50'],
            'wall_p95_ms'  => $stats['p95'],
            'wall_p99_ms'  => $stats['p99'],
        ], JSON_UNESCAPED_SLASHES));
    }

    // ----------------------------------------------------------------
    // Deterministic staging
    // ----------------------------------------------------------------

    /**
     * Seed a fixed-seed ledger dataset for one creator: ONE settlement
     * transaction carrying N entries — 3N/5 credits (gross_sales, 2) and
     * 2N/5 debits (platform_fee, 1) — inserted in fixed row order with
     * chunked batch inserts. Payable oracle: 4N/5.
     */
    private function stageLedgerDataset(int $creatorId, int $entryCount, string $currency): int
    {
        $now = date('Y-m-d H:i:s');

        db()->table('ledger_accounts')->insert([
            'owner_type'  => 'creator',
            'creator_id'  => $creatorId,
            'currency'    => $currency,
            'account_key' => 'creator:' . $creatorId . ':' . $currency,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $accountId = (int) db()->insertID();

        db()->table('ledger_transactions')->insert([
            'txn_ref'    => 'LT-SCALE-' . $creatorId,
            'kind'       => 'order_settlement',
            'currency'   => $currency,
            'created_at' => $now,
        ]);
        $txnId = (int) db()->insertID();

        $chunk = 500;
        $rows  = [];

        for ($i = 0; $i < $entryCount; $i++) {
            $isCredit = ($i % 5) < 3;

            $rows[] = [
                'ledger_transaction_id' => $txnId,
                'ledger_account_id'     => $accountId,
                'direction'              => $isCredit ? 'credit' : 'debit',
                'category'              => $isCredit ? 'gross_sales' : 'platform_fee',
                'amount_minor'          => $isCredit ? 2 : 1,
                'currency'              => $currency,
                'created_at'            => $now,
            ];

            if (count($rows) === $chunk) {
                db()->table('ledger_entries')->insertBatch($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            db()->table('ledger_entries')->insertBatch($rows);
        }

        // Exact oracle: with N divisible by 5, credit rows = 3N/5 × 2,
        // debit rows = 2N/5 × 1 → payable = 4N/5.
        $expected = ((3 * $entryCount) / 5) * 2 - ((2 * $entryCount) / 5) * 1;

        $this->assertSame($expected, 4 * $entryCount / 5, 'The oracle arithmetic is self-consistent.');

        return (int) $expected;
    }

    private function insertUser(): int
    {
        db()->table('users')->insert([
            'username' => 'scale-' . substr(uniqid('', true), 0, 25),
        ]);

        return (int) db()->insertID();
    }

    private function seedPayable(int $creatorId, string $currency, int $payable): void
    {
        $now = date('Y-m-d H:i:s');

        db()->table('ledger_accounts')->insert([
            'owner_type'  => 'creator',
            'creator_id'  => $creatorId,
            'currency'    => $currency,
            'account_key' => 'creator:' . $creatorId . ':' . $currency,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $accountId = (int) db()->insertID();

        db()->table('ledger_transactions')->insert([
            'txn_ref'    => 'LT-PAYSEED-' . $currency . '-' . $creatorId,
            'kind'       => 'order_settlement',
            'currency'   => $currency,
            'created_at' => $now,
        ]);
        $txnId = (int) db()->insertID();

        db()->table('ledger_entries')->insert([
            'ledger_transaction_id' => $txnId,
            'ledger_account_id'     => $accountId,
            'direction'             => 'credit',
            'category'              => 'gross_sales',
            'amount_minor'          => $payable,
            'currency'              => $currency,
            'created_at'            => $now,
        ]);
    }

    private function insertPendingPaymentOrder(int $buyerId, string $orderNumber): int
    {
        db()->table('orders')->insert([
            'order_number'     => $orderNumber,
            'buyer_id'         => $buyerId,
            'status'           => 'pending_payment',
            'currency'         => 'USD',
            'subtotal_minor'   => 900,
            'total_minor'      => 900,
            'idempotency_key'  => 'scale-' . uniqid('', true),
            'created_at'       => date('Y-m-d H:i:s'),
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);

        return (int) db()->insertID();
    }

    private function insertInitiatedAttempt(int $orderId, string $providerReference, int $amount): int
    {
        db()->table('payment_attempts')->insert([
            'attempt_ref'        => 'PA-' . substr(bin2hex(random_bytes(16)), 0, 22),
            'order_id'           => $orderId,
            'provider'           => 'fake',
            'provider_reference' => $providerReference,
            'amount_minor'       => $amount,
            'currency'           => 'USD',
            'status'             => 'initiated',
            'redirect_url'       => '/webhooks/fake/pay-sandbox?ref=' . $providerReference,
            'return_url'         => '/account/orders',
            'cancel_url'         => null,
            'idempotency_key'    => 'scale-' . uniqid('', true),
            'created_at'         => date('Y-m-d H:i:s'),
            'updated_at'         => date('Y-m-d H:i:s'),
            'expires_at'         => date('Y-m-d H:i:s', time() + 3600),
        ]);

        return (int) db()->insertID();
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

    /**
     * @param list<float> $values
     *
     * @return array{p50: float, p95: float, p99: float}
     */
    private function percentiles(array $values): array
    {
        sort($values);

        $at = static function (array $sorted, float $q): float {
            $index = (int) floor($q * (count($sorted) - 1));

            return (float) $sorted[$index];
        };

        return [
            'p50' => $at($values, 0.50),
            'p95' => $at($values, 0.95),
            'p99' => $at($values, 0.99),
        ];
    }
}
