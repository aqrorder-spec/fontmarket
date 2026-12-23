<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Modules\Finance\Domain\Entities\LedgerAccount;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\Models\LedgerAccountModel;
use Modules\Finance\Infrastructure\Models\LedgerTransactionModel;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerAccountRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerTransactionRepository;
use Tests\Support\Finance\FixedClock;
use Tests\Support\TestCase;

/**
 * ADR-0028 finance idempotency anchors (audit FIN-SCHEMA-001/002/003 @
 * a9d1743c) on the SQLite tests lane: the derived keys (account_key,
 * source_key) are written by the repositories, and the UNIQUE indexes
 * PHYSICALLY reject the racing duplicates the application-level guards
 * could miss (NULL creator_id platform rows were invisible to the old
 * three-column UNIQUE; settlement/refund/payout re-append had no
 * schema anchor; payout transfer rows had no unique backstop).
 *
 * @group Database
 *
 * @covers FIN-001 FIN-002 FIN-004 FIN-005 (ADR-0028)
 */
final class FinanceIdempotencyAnchorsTest extends TestCase
{
    private const CREATOR_ID = 5;

    protected function setUp(): void
    {
        parent::setUp();

        DatabaseProvider::migrate();

        if (! \Tests\Support\Table::exists('users')) {
            $forge = \Config\Database::forge();
            $forge->addField([
                'id'    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'email' => ['type' => 'VARCHAR', 'constraint' => 255],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('users', true);
        }

        foreach ([self::CREATOR_ID, 99, 42] as $id) {
            if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() === null) {
                db()->table('users')->insert(['id' => $id, 'email' => sprintf('anchor-user-%d@example.test', $id)]);
            }
        }

        foreach ([77] as $orderId) {
            if (db()->table('orders')->select('id')->where('id', $orderId)->limit(1)->get()->getRowArray() === null) {
                db()->table('orders')->insert([
                    'id'             => $orderId,
                    'order_number'   => 'FM-Anchor-' . $orderId,
                    'buyer_id'       => 99,
                    'status'         => 'fulfilled',
                    'currency'       => 'USD',
                    'subtotal_minor' => 1250000,
                    'discount_minor' => 0,
                    'fee_minor'      => 0,
                    'tax_minor'      => 0,
                    'total_minor'    => 1250000,
                    'idempotency_key' => 'anchor-order-' . $orderId,
                    'created_at'     => '2026-12-18 10:00:00',
                    'updated_at'     => '2026-12-18 10:00:00',
                ]);
            }
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Derived anchors (unit-level semantics)
    // ----------------------------------------------------------------

    public function testDerivedAnchorFormats(): void
    {
        self::assertSame('platform:USD', LedgerAccount::deriveAccountKey('platform', null, 'USD'));
        self::assertSame('creator:42:IDR', LedgerAccount::deriveAccountKey('creator', 42, 'IDR'));

        self::assertSame(
            'order_settlement:77',
            LedgerTransaction::deriveSourceKey(LedgerTransactionKind::ORDER_SETTLEMENT, 77, null, null),
        );
        self::assertSame(
            'refund_adjustment:RF-abc',
            LedgerTransaction::deriveSourceKey(LedgerTransactionKind::REFUND_ADJUSTMENT, null, 'RF-abc', null),
        );
        self::assertSame(
            'payout:PO-xyz',
            LedgerTransaction::deriveSourceKey(LedgerTransactionKind::PAYOUT, null, null, 'PO-xyz'),
        );
        self::assertNull(
            LedgerTransaction::deriveSourceKey(LedgerTransactionKind::ADJUSTMENT, null, null, null),
            'Manual adjustments carry no business source and stay un-anchored (multiple allowed).',
        );
    }

    // ----------------------------------------------------------------
    // FIN-SCHEMA-001: platform account singleton per currency
    // ----------------------------------------------------------------

    public function testRepositoryWritesAccountKeyAndTheUniqueRejectsASecondPlatformRow(): void
    {
        $accounts = new DatabaseLedgerAccountRepository(new LedgerAccountModel(), new FixedClock());

        $platform = $accounts->findOrCreatePlatformAccount('USD');

        $stored = db()->table('ledger_accounts')->select('account_key')->where('id', $platform->id)->get()->getRowArray();
        self::assertSame('platform:USD', $stored['account_key'], 'The repository writes the derived anchor.');

        // The racing duplicate the old (owner_type, creator_id, currency)
        // UNIQUE could never see (NULL creator_id): a direct second insert
        // is now physically rejected.
        $rowsBefore = db()->table('ledger_accounts')->countAllResults();

        try {
            db()->table('ledger_accounts')->insert([
                'owner_type'  => 'platform',
                'creator_id'  => null,
                'currency'    => 'USD',
                'account_key' => 'platform:USD',
            ]);
            self::fail('The UNIQUE(account_key) must reject the second platform row per currency (FIN-SCHEMA-001).');
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            // Expected: physical rejection by the unique index.
        }

        self::assertSame($rowsBefore, db()->table('ledger_accounts')->countAllResults());
    }

    // ----------------------------------------------------------------
    // FIN-SCHEMA-002: one ledger row per business fact
    // ----------------------------------------------------------------

    public function testAppendTransactionWritesSourceKeyAndRejectsTheSecondSettlement(): void
    {
        $transactions = new DatabaseLedgerTransactionRepository(
            new LedgerTransactionModel(),
            new \Modules\Finance\Infrastructure\Models\LedgerEntryModel(),
            new FixedClock(),
        );

        $first = LedgerTransaction::new(
            'LT-' . self::opaque('settlement-a'),
            LedgerTransactionKind::ORDER_SETTLEMENT,
            'USD',
            77,
            null,
            null,
        );

        $firstId = $transactions->appendTransaction($first, []);
        $stored  = db()->table('ledger_transactions')->select('source_key')->where('id', $firstId)->get()->getRowArray();
        self::assertSame('order_settlement:77', $stored['source_key']);

        $second = LedgerTransaction::new(
            'LT-' . self::opaque('settlement-b'),
            LedgerTransactionKind::ORDER_SETTLEMENT,
            'USD',
            77,
            null,
            null,
        );

        try {
            $transactions->appendTransaction($second, []);
            self::fail('The second settlement for the same order must be physically rejected (FIN-SCHEMA-002).');
        } catch (\RuntimeException $rejected) {
            self::assertStringContainsString('duplicate business source', $rejected->getMessage());
        }

        self::assertCount(1, db()->table('ledger_transactions')->where('order_id', 77)->get()->getResultArray());
    }

    public function testManualAdjustmentsStayUnanchoredAndCoexist(): void
    {
        db()->table('ledger_transactions')->insert([
            'txn_ref'    => 'LT-' . self::opaque('adj-a'),
            'kind'       => LedgerTransactionKind::ADJUSTMENT,
            'currency'   => 'USD',
            'source_key' => null,
            'created_at' => '2026-12-23 10:00:00',
        ]);
        db()->table('ledger_transactions')->insert([
            'txn_ref'    => 'LT-' . self::opaque('adj-b'),
            'kind'       => LedgerTransactionKind::ADJUSTMENT,
            'currency'   => 'USD',
            'source_key' => null,
            'created_at' => '2026-12-23 10:05:00',
        ]);

        self::assertSame(2, db()->table('ledger_transactions')->where('kind', LedgerTransactionKind::ADJUSTMENT)->countAllResults());
    }

    // ----------------------------------------------------------------
    // FIN-SCHEMA-003: one payout transfer row per request
    // ----------------------------------------------------------------

    public function testPayoutTransferSecondRowForTheSameRequestIsRejected(): void
    {
        db()->table('payout_requests')->insert([
            'payout_ref'   => 'PO-' . self::opaque('req-1'),
            'creator_id'   => self::CREATOR_ID,
            'amount_minor' => 50000,
            'currency'     => 'USD',
            'status'       => 'processed',
            'requested_by' => 99,
            'created_at'   => '2026-12-23 10:00:00',
            'updated_at'   => '2026-12-23 10:00:00',
        ]);
        $requestId = (int) db()->insertID();

        db()->table('payout_transactions')->insert([
            'payout_request_id' => $requestId,
            'provider_ref'      => 'BANK-1',
            'amount_minor'      => 50000,
            'currency'          => 'USD',
            'status'            => 'sent',
            'created_at'        => '2026-12-23 10:05:00',
            'updated_at'        => '2026-12-23 10:05:00',
        ]);

        try {
            db()->table('payout_transactions')->insert([
                'payout_request_id' => $requestId,
                'provider_ref'      => 'BANK-1-race',
                'amount_minor'      => 50000,
                'currency'          => 'USD',
                'status'            => 'sent',
                'created_at'        => '2026-12-23 10:06:00',
                'updated_at'        => '2026-12-23 10:06:00',
            ]);
            self::fail('The second payout transfer row for the same request must be rejected (FIN-SCHEMA-003).');
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            // Expected: the UNIQUE payout_request_id backstop.
        }

        self::assertSame(1, db()->table('payout_transactions')->where('payout_request_id', $requestId)->countAllResults());
    }

    private static function opaque(string $seed): string
    {
        return substr(sha1($seed), 0, 22);
    }
}
