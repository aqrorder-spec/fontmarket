<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;
use Common\State\InvalidTransitionException;
use Modules\Finance\Application\Commands\ProcessPayout;
use Modules\Finance\Domain\Entities\PayoutRequest;
use Modules\Finance\Domain\Enums\PayoutRequestStatus;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerEntryRepository;
use Modules\Finance\Infrastructure\Models\LedgerEntryModel;
use Modules\Finance\Infrastructure\Models\LedgerTransactionModel;
use Modules\Finance\Infrastructure\Models\PayoutRequestModel;
use Modules\Finance\Infrastructure\Models\PayoutTransactionModel;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerAccountRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerTransactionRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutRequestRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutTransactionRepository;
use Tests\Support\Finance\FixedClock;
use Tests\Support\TestCase;

/**
 * ProcessPayout serialization + atomicity (audit FIN-001/FIN-003, wave 3):
 *
 *   - FIN-003: the outbox append + audit record run INSIDE the payout
 *     boundary — a failure at ANY point in the boundary (simulated by a
 *     throwing outbox append) leaves NOTHING persisted: no
 *     payout_transactions row, no ledger transaction/entries, and the
 *     payout request stays 'approved' (the pre-wave-3 append-after-commit
 *     would have persisted the whole payout and THEN failed at the event).
 *   - FIN-001: a payout request raced past 'approved' by a parallel
 *     worker surfaces the typed transition failure and writes nothing.
 *   - happy path: one boundary persists the movement + ledger + request
 *     move + outbox event together.
 *
 * @covers FIN-001 FIN-003 FIN-005
 */
final class ProcessPayoutSerializationTest extends TestCase
{
    private const CREATOR_ID = 5;

    private FixedClock $clock;

    private DatabasePayoutRequestRepository $requests;

    protected function setUp(): void
    {
        parent::setUp();

        DatabaseProvider::migrate();

        // FK parents (see FinanceRepositoryTest's staging pattern).
        if (! \Tests\Support\Table::exists('users')) {
            $forge = \Config\Database::forge();
            $forge->addField([
                'id'    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'email' => ['type' => 'VARCHAR', 'constraint' => 255],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('users', true);
        }

        foreach ([self::CREATOR_ID, 99] as $id) {
            if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() === null) {
                db()->table('users')->insert(['id' => $id, 'email' => sprintf('payout-user-%d@example.test', $id)]);
            }
        }

        $this->clock    = new FixedClock();
        $this->requests = new DatabasePayoutRequestRepository(
            model(PayoutRequestModel::class),
            $this->clock,
        );
    }

    public function testAFailureInsideTheBoundaryPersistsNothing(): void
    {
        $requestId = $this->approvedPayout();

        try {
            $this->command(outbox: new ThrowingOutbox())->handle(self::approver(), $requestId, 'PROV-REF-1');

            self::fail('The in-boundary failure must surface.');
        } catch (\RuntimeException) {
            // the injected outbox failure surfaced after rollback
        }

        // NOTHING persisted: no outbound transaction row...
        self::assertSame(0, (int) db()->table('payout_transactions')->where('payout_request_id', $requestId)->countAllResults());
        // ...no ledger transaction for the payout reference...
        self::assertSame(0, (int) db()->table('ledger_transactions')->where('source_key', 'payout:PO-FinSer00000000001')->countAllResults());
        // ...no ledger entries at all (the accounts were lazily created
        // inside the rolled-back boundary)...
        self::assertSame(0, (int) db()->table('ledger_entries')->where('category', 'payout')->countAllResults());
        // ...and the payout request itself stays 'approved'.
        self::assertSame('approved', $this->requests->find($requestId)?->status);
    }

    public function testAPayoutRacingPastApprovedSurfacesTheTypedFailureAndWritesNothing(): void
    {
        $requestId = $this->approvedPayout();

        // A parallel worker processed the payout between this command's
        // scan and its conditional write (FIN-001): the canonical state
        // is already 'processed'.
        db()->table('payout_requests')->where('id', $requestId)->update([
            'status'       => 'processed',
            'processed_at' => '2026-12-23 12:00:00',
        ]);

        try {
            $this->command()->handle(self::approver(), $requestId, 'PROV-REF-2');

            self::fail('The raced payout must surface the typed transition failure.');
        } catch (InvalidTransitionException $failure) {
            self::assertStringContainsString('processed', $failure->getMessage());
        }

        // The raced request moved NOTHING under this command.
        self::assertSame(0, (int) db()->table('payout_transactions')->where('payout_request_id', $requestId)->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_transactions')->where('source_key', 'payout:PO-FinSer00000000001')->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_entries')->where('category', 'payout')->countAllResults());
    }

    public function testTheHappyPathPersistsMovementLedgerRequestAndEventInOneBoundary(): void
    {
        $requestId = $this->approvedPayout();

        $outbox = new CapturingOutbox();

        $this->command(outbox: $outbox)->handle(self::approver(), $requestId, 'PROV-REF-3');

        // The outbound movement + the ledger anchor + the request move all
        // persisted together.
        self::assertSame(1, (int) db()->table('payout_transactions')->where('payout_request_id', $requestId)->countAllResults());
        self::assertSame(1, (int) db()->table('ledger_transactions')->where('source_key', 'payout:PO-FinSer00000000001')->countAllResults());
        self::assertSame('processed', $this->requests->find($requestId)?->status);

        // FIN-003 (wave 3): the outbox event was appended INSIDE the
        // boundary — the captured event proves the append happened before
        // the commit completed.
        self::assertSame(['finance.payout_completed'], $outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // F-05 (financial P0 wave): the processing-time overdraw guard
    // ----------------------------------------------------------------

    public function testProcessingRefusesWhenThePayableDroppedBelowTheReservations(): void
    {
        $requestId = $this->approvedPayout();

        // A refund dropped the creator's payable below the reserved slice
        // (4000 reserved, 2000 payable after the refund debit).
        $accounts = new DatabaseLedgerAccountRepository(
            model(\Modules\Finance\Infrastructure\Models\LedgerAccountModel::class),
            $this->clock,
        );
        $account = $accounts->findOrCreateCreatorAccount(self::CREATOR_ID, 'USD');

        db()->table('ledger_transactions')->insert([
            'txn_ref'    => 'LT-FinSerRefund0001',
            'kind'       => 'refund_adjustment',
            'currency'   => 'USD',
            'created_at' => '2026-12-23 12:05:00',
        ]);
        $refundTxnId = (int) db()->insertID();

        db()->table('ledger_entries')->insert([
            'ledger_transaction_id' => $refundTxnId,
            'ledger_account_id'     => $account->id,
            'direction'             => 'debit',
            'category'              => 'refund',
            'amount_minor'          => 2000,
            'currency'              => 'USD',
            'created_at'            => '2026-12-23 12:05:00',
        ]);

        try {
            $this->command()->handle(self::approver(), $requestId, 'PROV-REF-OVERDRAWN');

            self::fail('The overdrawn processing must refuse.');
        } catch (\Modules\Finance\Domain\Exceptions\PayoutOverdrawn $refused) {
            self::assertStringContainsString('overdraw', $refused->getMessage());
        }

        // The request stays approved for ops resolution; nothing was booked.
        self::assertSame('approved', $this->requests->find($requestId)?->status);
        self::assertSame(0, (int) db()->table('payout_transactions')->where('payout_request_id', $requestId)->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_entries')->where('category', 'payout')->countAllResults());
    }

    // ----------------------------------------------------------------
    // FIN-CP02/F04: the stored currency whitelist re-asserted at the
    // processing lane (fail closed — a legacy/foreign row never books)
    // ----------------------------------------------------------------

    public function testAnApprovedRequestCarryingAnUnsupportedCurrencyIsRefusedFailClosed(): void
    {
        // A legacy/foreign row: staged directly (RequestPayout now
        // asserts the whitelist at write time, so this row could only
        // pre-date that gate or arrive by data manipulation).
        $requestId = $this->requests->insert(
            PayoutRequest::new('PO-FinSerEur00000000001', self::CREATOR_ID, 4000, 'EUR', 99, 'legacy'),
        );

        $scanned = $this->requests->find($requestId);

        $this->requests->updateStatus(
            $scanned->withStatus(PayoutRequestStatus::Approved->value, $this->clock->now()),
            'requested',
        );

        try {
            $this->command()->handle(self::approver(), $requestId, 'PROV-REF-EUR');

            self::fail('An unsupported stored currency must refuse processing (fail closed).');
        } catch (\RuntimeException $refused) {
            self::assertStringContainsString('EUR', $refused->getMessage());
            self::assertStringContainsString('fail closed', $refused->getMessage());
        }

        // The request stays 'approved' for ops resolution; nothing booked.
        self::assertSame('approved', $this->requests->find($requestId)?->status);
        self::assertSame(0, (int) db()->table('payout_transactions')->where('payout_request_id', $requestId)->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_entries')->where('category', 'payout')->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_accounts')->countAllResults(), 'No EUR account bucket is minted.');
    }

    // ----------------------------------------------------------------
    // Fixture helpers
    // ----------------------------------------------------------------

    private function approvedPayout(): int
    {
        $requestId = $this->requests->insert(
            PayoutRequest::new('PO-FinSer00000000001', self::CREATOR_ID, 4000, 'USD', 99, 'monthly'),
        );

        $scanned = $this->requests->find($requestId);

        $this->requests->updateStatus(
            $scanned->withStatus(PayoutRequestStatus::Approved->value, $this->clock->now()),
            'requested',
        );

        // F-05 (financial P0 wave): the processing-time revalidation
        // requires the creator's ledger payable to cover the active
        // reservations — the fixture seeds the earnings the request
        // reserved against (a settlement-shaped ledger transaction with
        // the creator's gross_sales credit line).
        $accounts = new DatabaseLedgerAccountRepository(
            model(\Modules\Finance\Infrastructure\Models\LedgerAccountModel::class),
            $this->clock,
        );
        $account = $accounts->findOrCreateCreatorAccount(self::CREATOR_ID, 'USD');

        db()->table('ledger_transactions')->insert([
            'txn_ref'     => 'LT-FinSerPayable0001',
            'kind'        => 'order_settlement',
            'currency'    => 'USD',
            'created_at'  => '2026-12-23 12:00:00',
        ]);
        $ledgerTxnId = (int) db()->insertID();

        db()->table('ledger_entries')->insert([
            'ledger_transaction_id' => $ledgerTxnId,
            'ledger_account_id'    => $account->id,
            'direction'            => 'credit',
            'category'             => 'gross_sales',
            'amount_minor'         => 4000,
            'currency'             => 'USD',
            'created_at'           => '2026-12-23 12:00:00',
        ]);

        return $requestId;
    }

    private function command(?OutboxInterface $outbox = null): ProcessPayout
    {
        return new ProcessPayout(
            $this->requests,
            new DatabasePayoutTransactionRepository(model(PayoutTransactionModel::class), $this->clock),
            new DatabaseLedgerAccountRepository(model(\Modules\Finance\Infrastructure\Models\LedgerAccountModel::class), $this->clock),
            new DatabaseLedgerTransactionRepository(
                model(LedgerTransactionModel::class),
                model(LedgerEntryModel::class),
                $this->clock,
            ),
            new DatabaseLedgerEntryRepository(model(LedgerEntryModel::class), $this->clock),
            $outbox ?? new CapturingOutbox(),
            new NullAudit(),
            $this->clock,
        );
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): ProcessPayout owns its gate —
     * the lane drives it with a FINANCE_PAYOUTS_APPROVE approver.
     */
    private static function approver(): ActorContext
    {
        return new ActorContext(
            99,
            'finance-approver@example.test',
            ['finance'],
            [Permissions::FINANCE_PAYOUTS_APPROVE],
            'req_payout_serialization',
        );
    }
}

/**
 * FIN-003 failure injection: the append throws — simulating an outbox
 * write failure INSIDE the payout boundary.
 *
 * @internal
 */
final class ThrowingOutbox implements OutboxInterface
{
    public function append(DomainEvent $event): void
    {
        throw new \RuntimeException('simulated outbox append failure (in-boundary injection)');
    }
}

/**
 * FIN-003 happy-path capture: records appended events (the in-boundary
 * append order is observable).
 *
 * @internal
 */
final class CapturingOutbox implements OutboxInterface
{
    /** @var list<DomainEvent> */
    public array $events = [];

    public function append(DomainEvent $event): void
    {
        $this->events[] = $event;
    }

    /** @return list<string> */
    public function eventNames(): array
    {
        return array_map(static fn (DomainEvent $event): string => $event->eventName(), $this->events);
    }
}

/**
 * Audit double (in-memory): the audit-row write itself is a Database
 * concern exercised by the real writer lanes; this lane isolates the
 * boundary semantics.
 *
 * @internal
 */
final class NullAudit implements AuditWriterInterface
{
    public array $actions = [];

    public function record(string $action, string $entityType, int|string|null $entityId, array $context = []): void
    {
        $this->actions[] = $action;
    }
}
