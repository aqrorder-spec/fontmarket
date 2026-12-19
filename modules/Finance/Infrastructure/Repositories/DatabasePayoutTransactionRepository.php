<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Modules\Finance\Domain\Contracts\PayoutTransactionRepositoryInterface;
use Modules\Finance\Domain\Entities\PayoutTransaction;
use Modules\Finance\Infrastructure\Models\PayoutTransactionModel;

/**
 * payout_transactions database repository (FIN-005/006).
 *
 * @covers FIN-005 FIN-006
 */
final class DatabasePayoutTransactionRepository implements PayoutTransactionRepositoryInterface
{
    private const COLUMNS = 'id, payout_request_id, provider_ref, amount_minor, currency, status, created_at, updated_at';

    public function __construct(
        private readonly PayoutTransactionModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insert(PayoutTransaction $transaction): int
    {
        $now = $this->clock->nowString();

        $builder = $this->model->builder();
        $builder->insert([
            'payout_request_id' => $transaction->payoutRequestId,
            'provider_ref'      => $transaction->providerRef,
            'amount_minor'      => $transaction->amountMinor,
            'currency'          => $transaction->currency,
            'status'            => $transaction->status,
            'created_at'        => $transaction->createdAt?->format('Y-m-d H:i:s') ?? $now,
            'updated_at'        => $transaction->updatedAt?->format('Y-m-d H:i:s') ?? $now,
        ]);

        return (int) $this->model->db->insertID();
    }

    public function find(int $id): ?PayoutTransaction
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? PayoutTransaction::fromRow($row) : null;
    }

    public function updateStatus(PayoutTransaction $transaction): void
    {
        $this->model->builder()
            ->where('id', $transaction->id)
            ->update([
                'status'     => $transaction->status,
                'updated_at' => $this->clock->nowString(),
            ]);
    }

    public function listSentOlderThan(int $windowSeconds, int $limit): array
    {
        $cutoff = $this->clock->now()
            ->modify(sprintf('-%d seconds', max(0, $windowSeconds)))
            ->format('Y-m-d H:i:s');

        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('status', 'sent')
            ->where('created_at <=', $cutoff)
            ->orderBy('id', 'ASC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): PayoutTransaction => PayoutTransaction::fromRow($row), $rows);
    }

    public function listForRequest(int $payoutRequestId): array
    {
        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('payout_request_id', $payoutRequestId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): PayoutTransaction => PayoutTransaction::fromRow($row), $rows);
    }

    public function listAll(PageRequest $page): PageResult
    {
        $total = $this->model->builder()->countAllResults(false);

        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $items = array_map(static fn (array $row): PayoutTransaction => PayoutTransaction::fromRow($row), $rows);

        return new PageResult($items, $page->page, $page->perPage, $total);
    }
}
