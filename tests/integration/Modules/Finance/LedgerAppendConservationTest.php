<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerAccountRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerTransactionRepository;
use Modules\Finance\Infrastructure\Models\LedgerAccountModel;
use Modules\Finance\Infrastructure\Models\LedgerEntryModel;
use Modules\Finance\Infrastructure\Models\LedgerTransactionModel;
use RuntimeException;
use Tests\Support\Finance\FixedClock;
use Tests\Support\TestCase;

/**
 * FIN-CP02/F03 — the conservation guard AT the append seam, over the
 * REAL repository on the migrated SQLite schema:
 *
 *   - a legal batch passes through and persists;
 *   - an UNBALANCED batch is rejected BEFORE any database work — zero
 *     transaction/entry rows persist (the silent-persistence defect
 *     class is closed at the seam).
 *
 * @group Database
 *
 * @covers FIN-002 FIN-003 FIN-CP02/F03
 */
final class LedgerAppendConservationTest extends TestCase
{
    private const CREATOR_ID = 961;

    private DatabaseLedgerTransactionRepository $repository;

    private int $creatorAccountId;

    private int $platformAccountId;

    protected function setUp(): void
    {
        parent::setUp();

        DatabaseProvider::migrate();

        // FK parents (the ProcessPayoutSerializationTest staging pattern).
        if (! \Tests\Support\Table::exists('users')) {
            $forge = \Config\Database::forge();
            $forge->addField([
                'id'    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'email' => ['type' => 'VARCHAR', 'constraint' => 255],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('users', true);
        }

        if (db()->table('users')->select('id')->where('id', self::CREATOR_ID)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert(['id' => self::CREATOR_ID, 'email' => 'f03-conservation@example.test']);
        }

        $clock = new FixedClock();

        $accounts = new DatabaseLedgerAccountRepository(model(LedgerAccountModel::class), $clock);

        $this->creatorAccountId  = (int) $accounts->findOrCreateCreatorAccount(self::CREATOR_ID, 'USD')->id;
        $this->platformAccountId = (int) $accounts->findOrCreatePlatformAccount('USD')->id;

        $this->repository = new DatabaseLedgerTransactionRepository(
            model(LedgerTransactionModel::class),
            model(LedgerEntryModel::class),
            $clock,
        );
    }

    public function testALegalBatchAppendsAndPersists(): void
    {
        $transaction = LedgerTransaction::new('LT-F03Int00000000001', LedgerTransactionKind::ORDER_SETTLEMENT, 'USD');

        $entries = [
            LedgerEntry::new($this->creatorAccountId, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, 3000, 'USD'),
            LedgerEntry::new($this->platformAccountId, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::GROSS_SALES, 3000, 'USD'),
            LedgerEntry::new($this->platformAccountId, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::CREATOR_PAYABLE, 3000, 'USD'),
        ];

        $id = $this->repository->appendTransaction($transaction, $entries);

        self::assertGreaterThan(0, $id);
        self::assertSame(1, (int) db()->table('ledger_transactions')->where('txn_ref', 'LT-F03Int00000000001')->countAllResults(), 'The legal batch persisted its transaction row.');
        self::assertSame(3, (int) db()->table('ledger_entries')->where('ledger_transaction_id', $id)->countAllResults(), 'The legal batch persisted every entry.');
    }

    public function testAnUnbalancedBatchIsRejectedBeforeAnyWrite(): void
    {
        $transaction = LedgerTransaction::new('LT-F03Int00000000002', LedgerTransactionKind::ORDER_SETTLEMENT, 'USD');

        // The dropped mirror leg: the platform gross debit is missing.
        $entries = [
            LedgerEntry::new($this->creatorAccountId, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, 3000, 'USD'),
            LedgerEntry::new($this->platformAccountId, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::CREATOR_PAYABLE, 3000, 'USD'),
        ];

        try {
            $this->repository->appendTransaction($transaction, $entries);
            self::fail('The unbalanced batch must be rejected at the seam (F03).');
        } catch (RuntimeException $rejected) {
            self::assertStringContainsString('conservation law is violated', $rejected->getMessage());
        }

        self::assertSame(0, (int) db()->table('ledger_transactions')->where('txn_ref', 'LT-F03Int00000000002')->countAllResults(), 'Nothing persisted — the guard fires before any database work.');
        self::assertSame(0, (int) db()->table('ledger_entries')->countAllResults());
    }
}
