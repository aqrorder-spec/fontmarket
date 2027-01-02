<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Services\LedgerBatchConservation;
use Modules\Finance\Infrastructure\Models\LedgerEntryModel;
use Modules\Finance\Infrastructure\Models\LedgerTransactionModel;

/**
 * ledger_transactions database repository (FIN-001/002/003). APPEND-ONLY:
 * there is NO update()/delete() here by design (invariant 9).
 * appendTransaction() writes the transaction row and every entry inside ONE
 * database transaction (transStart/transComplete).
 *
 * FIN-CP02/F03: every append is guarded by the T-account conservation law
 * (Domain\Services\LedgerBatchConservation::assertBalanced — the documented
 * F14 design's law, NOT the naive debit==credit reading) BEFORE any database
 * write: an unbalanced batch is rejected at the seam instead of persisting
 * silently.
 *
 * @covers FIN-001 FIN-002 FIN-003
 */
final class DatabaseLedgerTransactionRepository implements LedgerTransactionRepositoryInterface
{
    private const COLUMNS = 'id, txn_ref, order_id, refund_ref, payout_ref, kind, currency, commission_config_snapshot, created_at';

    public function __construct(
        private readonly LedgerTransactionModel $model,
        private readonly LedgerEntryModel $entryModel,
        private readonly Clock $clock,
    ) {
    }

    public function appendTransaction(LedgerTransaction $transaction, array $entries): int
    {
        // FIN-CP02/F03: the runtime conservation guard — PURE validation,
        // zero database work before it passes. The T-account law (see
        // LedgerBatchConservation) holds for every legal writer (settlement /
        // refund adjustment / payout); an unbalanced or cross-currency batch
        // is rejected here, never persisted.
        LedgerBatchConservation::assertBalanced($transaction, $entries);

        $db = \Config\Database::connect();
        $db->transStart();

        $now = $this->clock->nowString();

        try {
            $builder = $this->model->builder();
            $builder->insert([
                'txn_ref'                    => $transaction->txnRef,
                'order_id'                   => $transaction->orderId,
                'refund_ref'                 => $transaction->refundRef,
                'payout_ref'                 => $transaction->payoutRef,
                'kind'                       => $transaction->kind,
                'currency'                   => $transaction->currency,
                'source_key'                 => $transaction->sourceKey(),
                'commission_config_snapshot' => $transaction->commissionConfigSnapshot === null
                    ? null
                    : json_encode($transaction->commissionConfigSnapshot, JSON_THROW_ON_ERROR),
                'created_at'                 => $transaction->createdAt?->format('Y-m-d H:i:s') ?? $now,
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();

            // The nullable UNIQUE (source_key) rejects a racing duplicate
            // business fact (settlement/refund-adjustment/payout re-append):
            // surface it as the domain idempotency collision instead of a
            // raw driver error.
            throw new \RuntimeException(
                'Ledger append rejected (duplicate business source for kind "' . $transaction->kind
                . '" or insert failure): ' . $e->getMessage(),
                0,
                $e,
            );
        }

        $transactionId = (int) $this->model->db->insertID();

        $rows = [];

        foreach ($entries as $entry) {
            $rows[] = [
                'ledger_transaction_id' => $transactionId,
                'ledger_account_id'     => $entry->ledgerAccountId,
                'direction'            => $entry->direction,
                'category'             => $entry->category,
                'amount_minor'         => $entry->amountMinor,
                'currency'            => $entry->currency,
                'created_at'          => $entry->createdAt?->format('Y-m-d H:i:s') ?? $now,
            ];
        }

        if ($rows !== []) {
            try {
                $this->entryModel->builder()->insertBatch($rows);
            } catch (\Throwable $e) {
                $db->transRollback();

                throw new \RuntimeException('Ledger entry batch rejected: ' . $e->getMessage(), 0, $e);
            }
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            throw new \RuntimeException('Ledger transaction append failed: the database transaction rolled back.');
        }

        return $transactionId;
    }

    public function findByOrderAndKind(int $orderId, string $kind): ?LedgerTransaction
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('order_id', $orderId)
            ->where('kind', $kind)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? LedgerTransaction::fromRow($row) : null;
    }

    public function findByRefAndKind(string $refundRef, string $kind): ?LedgerTransaction
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('refund_ref', $refundRef)
            ->where('kind', $kind)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? LedgerTransaction::fromRow($row) : null;
    }

    public function findByRef(string $txnRef): ?LedgerTransaction
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('txn_ref', $txnRef)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? LedgerTransaction::fromRow($row) : null;
    }

    public function list(PageRequest $page, ?string $kind = null, ?int $orderId = null, ?string $payoutRef = null): PageResult
    {
        // CI4's where() does NOT accept callables (Closure keys land in the
        // compiled where array as offsets -> TypeError). Apply the optional
        // filters to each builder explicitly.
        $countBuilder = $this->model->builder();

        if ($kind !== null && $kind !== '') {
            $countBuilder->where('kind', $kind);
        }

        if ($orderId !== null && $orderId > 0) {
            $countBuilder->where('order_id', $orderId);
        }

        if ($payoutRef !== null && $payoutRef !== '') {
            $countBuilder->where('payout_ref', $payoutRef);
        }

        $total = $countBuilder->countAllResults();

        $rowsBuilder = $this->model->builder()->select(self::COLUMNS);

        if ($kind !== null && $kind !== '') {
            $rowsBuilder->where('kind', $kind);
        }

        if ($orderId !== null && $orderId > 0) {
            $rowsBuilder->where('order_id', $orderId);
        }

        if ($payoutRef !== null && $payoutRef !== '') {
            $rowsBuilder->where('payout_ref', $payoutRef);
        }

        $rows = $rowsBuilder
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $items = array_map(static fn (array $row): LedgerTransaction => LedgerTransaction::fromRow($row), $rows);

        return new PageResult($items, $page->page, $page->perPage, $total);
    }

    public function appliedTaxLiabilityReversalMinor(int $orderId): int
    {
        // The QueryBuilder join keeps the DBPrefix correct (the
        // netMinorForCreator pattern — never raw SQL in the tests env).
        $row = db()->table('ledger_entries e')
            ->selectSum('e.amount_minor', 'applied')
            ->join('ledger_transactions t', 't.id = e.ledger_transaction_id')
            ->where('t.order_id', $orderId)
            ->where('e.category', 'tax_liability')
            ->where('e.direction', 'debit')
            ->get()
            ->getRowArray();

        return (int) ($row['applied'] ?? 0);
    }
}
