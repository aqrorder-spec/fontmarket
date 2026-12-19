<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Infrastructure\Models\LedgerEntryModel;
use Modules\Finance\Infrastructure\Models\LedgerTransactionModel;

/**
 * ledger_transactions database repository (FIN-001/002/003). APPEND-ONLY:
 * there is NO update()/delete() here by design (invariant 9).
 * appendTransaction() writes the transaction row and every entry inside ONE
 * database transaction (transStart/transComplete).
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
        $db = \Config\Database::connect();
        $db->transStart();

        $now = $this->clock->nowString();

        $builder = $this->model->builder();
        $builder->insert([
            'txn_ref'                    => $transaction->txnRef,
            'order_id'                   => $transaction->orderId,
            'refund_ref'                 => $transaction->refundRef,
            'payout_ref'                 => $transaction->payoutRef,
            'kind'                       => $transaction->kind,
            'currency'                   => $transaction->currency,
            'commission_config_snapshot' => $transaction->commissionConfigSnapshot === null
                ? null
                : json_encode($transaction->commissionConfigSnapshot, JSON_THROW_ON_ERROR),
            'created_at'                 => $transaction->createdAt?->format('Y-m-d H:i:s') ?? $now,
        ]);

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
            $this->entryModel->builder()->insertBatch($rows);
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
        $where = static function (\CodeIgniter\Database\BaseBuilder $builder) use ($kind, $orderId, $payoutRef): void {
            if ($kind !== null && $kind !== '') {
                $builder->where('kind', $kind);
            }

            if ($orderId !== null && $orderId > 0) {
                $builder->where('order_id', $orderId);
            }

            if ($payoutRef !== null && $payoutRef !== '') {
                $builder->where('payout_ref', $payoutRef);
            }
        };

        $total = $this->model->builder()->where($where)->countAllResults(false);

        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->where($where)
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $items = array_map(static fn (array $row): LedgerTransaction => LedgerTransaction::fromRow($row), $rows);

        return new PageResult($items, $page->page, $page->perPage, $total);
    }
}
