<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Finance\Domain\Entities\LedgerTransaction;

/**
 * Ledger transaction repository (FIN-001/002/003). APPEND-ONLY: there is no
 * update()/delete() method by design (invariant 9) — corrections are new
 * 'reversal' transactions. appendTransaction() inserts the transaction AND
 * its entries inside ONE database transaction.
 *
 * @covers FIN-001 FIN-002 FIN-003
 */
interface LedgerTransactionRepositoryInterface
{
    /**
     * Append a transaction with its entries atomically (single DB
     * transaction; transStart/transComplete in the database impl).
     *
     * @param list<Modules\Finance\Domain\Entities\LedgerEntry> $entries
     *        entries not yet bound to a transaction id; the repository
     *        assigns the new transaction id to every entry.
     *
     * @return int the new ledger_transactions id
     */
    public function appendTransaction(LedgerTransaction $transaction, array $entries): int;

    /** Idempotency probe: settlement per (order, kind) exists? (invariant 6) */
    public function findByOrderAndKind(int $orderId, string $kind): ?LedgerTransaction;

    /** Idempotency probe: refund adjustment per (refund_ref, kind) exists? */
    public function findByRefAndKind(string $refundRef, string $kind): ?LedgerTransaction;

    public function findByRef(string $txnRef): ?LedgerTransaction;

    /**
     * Filtered listing (admin finance overview; caller gates
     * FINANCE_LEDGER_READ). Newest first.
     */
    public function list(PageRequest $page, ?string $kind = null, ?int $orderId = null, ?string $payoutRef = null): PageResult;

    /**
     * D17-BUILD-01 (TAX-001): the applied cumulative tax-liability
     * reversal for an order — SUM(ledger_entries.amount_minor) over the
     * order's transactions where category='tax_liability' and
     * direction='debit' (the ledger itself is the applied-state record;
     * the refund adjustment books the delta against it).
     */
    public function appliedTaxLiabilityReversalMinor(int $orderId): int;
}
