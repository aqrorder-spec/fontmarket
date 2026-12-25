<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Common\Pagination\PageRequest;
use Modules\Finance\Domain\Entities\CommissionRule;
use Modules\Finance\Domain\Entities\CreatorStatement;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Entities\PayoutReconciliationItem;
use Modules\Finance\Domain\Entities\PayoutTransaction;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Finance\Domain\Enums\PayoutRequestStatus;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\Models\CreatorStatementModel;
use Modules\Finance\Infrastructure\Models\LedgerEntryModel;
use Modules\Finance\Infrastructure\Models\LedgerTransactionModel;
use Modules\Finance\Infrastructure\Models\PayoutReconciliationItemModel;
use Modules\Finance\Infrastructure\Models\PayoutTransactionModel;
use Modules\Finance\Infrastructure\Repositories\DatabaseCommissionRuleRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseCreatorStatementRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerAccountRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerEntryRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerTransactionRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutReconciliationItemRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutRequestRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutTransactionRepository;
use Tests\Support\Finance\FixedClock;
use Tests\Support\TestCase;

/**
 * Finance repositories on the SQLite tests group (migration 1100):
 * append semantics, lazily created accounts, idempotency probes, and the
 * aggregate read queries (payable/totals) — mirrors the Order integration
 * lane (module migration staged in isolation; SQLite does not enforce the
 * users/orders FK parents).
 *
 * @group Database
 *
 * @covers PAY-006 FIN-001 FIN-002 FIN-003 FIN-004 FIN-006
 */
final class FinanceRepositoryTest extends TestCase
{
    private const CREATOR_ID = 5;

    private FixedClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        DatabaseProvider::migrate();

        // FK parent rows: ledger_accounts.creator_id and payout_requests'
        // creator/requested_by/approved_by all reference Shield users — the
        // Finance migration set never creates that table, so stage a
        // stand-in + the concrete ids this suite uses (5 creator, 99
        // requester, 42 approver) now the lane enforces FKs.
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
                db()->table('users')->insert(['id' => $id, 'email' => sprintf('finance-user-%d@example.test', $id)]);
            }
        }

        // ledger_transactions.order_id is FK-bound to orders (the shared
        // once-migration creates the table; the Finance lane alone does
        // not). Stage the order ids the append fixtures reference.
        foreach ([77] as $orderId) {
            if (db()->table('orders')->select('id')->where('id', $orderId)->limit(1)->get()->getRowArray() === null) {
                db()->table('orders')->insert([
                    'id'             => $orderId,
                    'order_number'   => 'FM-FIN-' . $orderId,
                    'buyer_id'       => 99,
                    'status'         => 'fulfilled',
                    'currency'       => 'USD',
                    'subtotal_minor' => 1250000,
                    'discount_minor' => 0,
                    'fee_minor'      => 0,
                    'tax_minor'      => 0,
                    'total_minor'    => 1250000,
                    'idempotency_key' => 'finance-order-' . $orderId,
                    'created_at'     => '2026-12-18 10:00:00',
                    'updated_at'     => '2026-12-18 10:00:00',
                ]);
            }
        }

        $this->clock = new FixedClock();
    }

    protected function tearDown(): void
    {
        // Rows only, FK-safe (Tests\Support\Table::truncateMaster). The
        // runner-based DatabaseProvider::regress() reverts the WHOLE batch —
        // it wiped the shared schema for every later test.
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testFindOrCreateCreatorAccountIsIdempotent(): void
    {
        $accounts = new DatabaseLedgerAccountRepository(
            new \Modules\Finance\Infrastructure\Models\LedgerAccountModel(),
            $this->clock,
        );

        $first  = $accounts->findOrCreateCreatorAccount(self::CREATOR_ID, 'USD');
        $second = $accounts->findOrCreateCreatorAccount(self::CREATOR_ID, 'USD');

        self::assertSame($first->id, $second->id, 'The creator account is created once per (creator, currency).');
        self::assertCount(1, $accounts->listForCreator(self::CREATOR_ID));

        $eurAccount = $accounts->findOrCreateCreatorAccount(self::CREATOR_ID, 'EUR');

        self::assertNotSame($first->id, $eurAccount->id, 'A second currency gets its own account.');
    }

    public function testPlatformAccountIsSingletonPerCurrency(): void
    {
        $accounts = new DatabaseLedgerAccountRepository(
            new \Modules\Finance\Infrastructure\Models\LedgerAccountModel(),
            $this->clock,
        );

        $first  = $accounts->findOrCreatePlatformAccount('USD');
        $second = $accounts->findOrCreatePlatformAccount('USD');

        self::assertSame($first->id, $second->id, 'The platform row is a singleton per currency (domain-side enforced).');
        self::assertNull($first->creatorId);
        self::assertTrue($first->isPlatform());
    }

    public function testAppendTransactionPersistsTransactionAndEntries(): void
    {
        $transactions = new DatabaseLedgerTransactionRepository(
            new LedgerTransactionModel(),
            new LedgerEntryModel(),
            $this->clock,
        );

        $accounts = new DatabaseLedgerAccountRepository(
            new \Modules\Finance\Infrastructure\Models\LedgerAccountModel(),
            $this->clock,
        );

        $creator  = $accounts->findOrCreateCreatorAccount(self::CREATOR_ID, 'USD');
        $platform = $accounts->findOrCreatePlatformAccount('USD');

        $transactionId = $transactions->appendTransaction(
            LedgerTransaction::new(
                'LT-IntegrationTest0000000001',
                LedgerTransactionKind::ORDER_SETTLEMENT,
                'USD',
                77,
                null,
                null,
                ['default' => false, 'rule_id' => 1, 'rate_bps' => 500, 'version' => 3],
            ),
            [
                LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, 3000, 'USD'),
                LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PLATFORM_FEE, 300, 'USD'),
                LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::GROSS_SALES, 3000, 'USD'),
                LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PLATFORM_FEE, 300, 'USD'),
                LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::CREATOR_PAYABLE, 2700, 'USD'),
            ],
        );

        self::assertGreaterThan(0, $transactionId);

        $found = $transactions->findByOrderAndKind(77, LedgerTransactionKind::ORDER_SETTLEMENT);

        self::assertNotNull($found, 'The (order, kind) idempotency probe finds the appended transaction.');
        self::assertSame($transactionId, $found->id);
        self::assertSame(
            ['default' => false, 'rule_id' => 1, 'rate_bps' => 500, 'version' => 3],
            $found->commissionConfigSnapshot,
            'The commission config snapshot round-trips as JSON (FIN-001).',
        );

        $entries = (new DatabaseLedgerEntryRepository(new LedgerEntryModel(), $this->clock))
            ->listForTransaction($transactionId);

        self::assertCount(5, $entries);
    }

    public function testNetMinorForCreatorAggregatesCreditsMinusDebits(): void
    {
        $this->appendLedgerFixture(10000, 1000, 500, 0);

        $entries = new DatabaseLedgerEntryRepository(new LedgerEntryModel(), $this->clock);

        self::assertSame(8500, $entries->netMinorForCreator(self::CREATOR_ID, 'USD'));
    }

    public function testTotalsForPeriodAggregatesPerCurrency(): void
    {
        $this->appendLedgerFixture(10000, 1000, 500, 300);

        $entries = new DatabaseLedgerEntryRepository(new LedgerEntryModel(), $this->clock);

        $totals = $entries->totalsForPeriod('2026-12-01 00:00:00', '2026-12-31 23:59:59');

        self::assertCount(1, $totals);
        self::assertSame('USD', $totals[0]['currency']);
        self::assertSame(10000, (int) $totals[0]['gross_minor']);
        self::assertSame(1000, (int) $totals[0]['fee_minor']);
        self::assertSame(500, (int) $totals[0]['refund_minor']);
        self::assertSame(300, (int) $totals[0]['payout_minor']);
    }

    public function testCommissionRuleRoundTripAndResolution(): void
    {
        $rules = new DatabaseCommissionRuleRepository(
            new \Modules\Finance\Infrastructure\Models\CommissionRuleModel(),
            $this->clock,
        );

        $rules->insert(CommissionRule::new('Any currency', 1500, null));
        $rules->insert(CommissionRule::new('USD specific', 2000, 'USD'));

        $active = $rules->activeRuleFor('USD');

        self::assertNotNull($active);
        self::assertSame(2000, $active->rateBps, 'Currency-specific rows beat any-currency rows.');

        $fallback = $rules->activeRuleFor('EUR');

        self::assertNotNull($fallback);
        self::assertSame(1500, $fallback->rateBps, 'Any-currency rows serve other currencies.');
    }

    public function testPayoutRequestInsertFindAndUpdateStatus(): void
    {
        $requests = new DatabasePayoutRequestRepository(
            new \Modules\Finance\Infrastructure\Models\PayoutRequestModel(),
            $this->clock,
        );

        $requestId = $requests->insert(
            \Modules\Finance\Domain\Entities\PayoutRequest::new('PO-IntegrationTest000001', self::CREATOR_ID, 4000, 'USD', 99, 'monthly'),
        );

        $found = $requests->find($requestId);

        self::assertNotNull($found);
        self::assertSame('requested', $found->status);

        $requests->updateStatus(
            $found
                ->withStatus(PayoutRequestStatus::Approved->value)
                ->withApprovedBy(42),
            'requested',
        );

        $approved = $requests->find($requestId);

        self::assertSame('approved', $approved->status);
        self::assertSame(42, $approved->approvedBy);
        self::assertSame(1, $requests->listForCreator(self::CREATOR_ID, PageRequest::of(1, 10, 'newest'))->total);
        self::assertSame(1, $requests->listByStatus('approved', PageRequest::of(1, 10, 'newest'))->total);
    }

    public function testCreatorStatementFindByPeriod(): void
    {
        $statements = new DatabaseCreatorStatementRepository(new CreatorStatementModel(), $this->clock);

        $start = new \DateTimeImmutable('2026-12-01 00:00:00');
        $end   = new \DateTimeImmutable('2026-12-31 23:59:59');

        $statementId = $statements->insert(CreatorStatement::new(
            self::CREATOR_ID,
            $start,
            $end,
            'USD',
            10000,
            1000,
            500,
            0,
            new \DateTimeImmutable('2026-12-18 12:00:00'),
        ));

        $found = $statements->findByPeriod(self::CREATOR_ID, $start, $end, 'USD');

        self::assertNotNull($found, 'The (creator, period, currency) UNIQUE probe finds the statement (FIN-003 idempotency).');
        self::assertSame($statementId, $found->id);
        self::assertSame(8500, $found->payableMinor, 'payable is computed at generation: gross - fee - refund.');
        self::assertSame(1, $statements->listForCreator(self::CREATOR_ID, PageRequest::of(1, 10, 'newest'))->total);
    }

    public function testPayoutTransactionLifecycleAndReconciliation(): void
    {
        $payoutRequests = new DatabasePayoutRequestRepository(
            new \Modules\Finance\Infrastructure\Models\PayoutRequestModel(),
            $this->clock,
        );

        $requestId = $payoutRequests->insert(
            \Modules\Finance\Domain\Entities\PayoutRequest::new('PO-IntegrationTest000002', self::CREATOR_ID, 4000, 'USD', 99),
        );

        $payoutTransactions = new DatabasePayoutTransactionRepository(new PayoutTransactionModel(), $this->clock);

        $transferId = $payoutTransactions->insert(PayoutTransaction::new($requestId, 4000, 'USD', 'PROV-1'));

        self::assertSame('sent', $payoutTransactions->find($transferId)->status);

        $sent = $payoutTransactions->listSentOlderThan(0, 10);

        self::assertCount(1, $sent, 'Window 0 (TBD default) makes every sent transfer due.');

        $reconciliation = new DatabasePayoutReconciliationItemRepository(new PayoutReconciliationItemModel(), $this->clock);

        $itemId = $reconciliation->insert(PayoutReconciliationItem::new($transferId, 4000, 'USD'));

        $item = $reconciliation->find($itemId);

        self::assertSame('pending', $item->status);

        $reconciliation->updateObservation($item->withObservation(4000, 'PROV-1'));

        self::assertSame('matched', $reconciliation->find($itemId)->status, 'Observed === expected → matched (fake provider, FIN-006).');
    }

    /**
     * Seed a creator ledger fixture (gross credit, fee debit, optional
     * refund/payout debits) through the append-only repository.
     */
    private function appendLedgerFixture(int $gross, int $fee, int $refund, int $payout): void
    {
        $accounts    = new DatabaseLedgerAccountRepository(
            new \Modules\Finance\Infrastructure\Models\LedgerAccountModel(),
            $this->clock,
        );
        $transactions = new DatabaseLedgerTransactionRepository(new LedgerTransactionModel(), new LedgerEntryModel(), $this->clock);

        $creator  = $accounts->findOrCreateCreatorAccount(self::CREATOR_ID, 'USD');
        $platform = $accounts->findOrCreatePlatformAccount('USD');

        // FIN-CP02/F03: the append seam's conservation guard now rejects
        // unbalanced batches — the fixture books the LEGAL settlement
        // shape (creator legs + the platform mirror + the payable leg), so
        // the aggregation numbers stay identical (the read paths filter
        // owner_type='creator', the platform legs are invisible to them).
        $entries = [
            LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, $gross, 'USD'),
            LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PLATFORM_FEE, $fee, 'USD'),
            LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::GROSS_SALES, $gross, 'USD'),
            LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PLATFORM_FEE, $fee, 'USD'),
            LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::CREATOR_PAYABLE, $gross - $fee, 'USD'),
        ];

        if ($refund > 0) {
            $entries[] = LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::REFUND, $refund, 'USD');
            $entries[] = LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::REFUND, $refund, 'USD');
        }

        if ($payout > 0) {
            $entries[] = LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PAYOUT, $payout, 'USD');
            $entries[] = LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PAYOUT, $payout, 'USD');
        }

        $transactions->appendTransaction(
            LedgerTransaction::new('LT-IntegrationFixture00000001', LedgerTransactionKind::ORDER_SETTLEMENT, 'USD', 77),
            $entries,
        );
    }
}
