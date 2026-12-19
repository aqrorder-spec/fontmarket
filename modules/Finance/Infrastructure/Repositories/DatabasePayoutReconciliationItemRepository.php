<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Modules\Finance\Domain\Contracts\PayoutReconciliationItemRepositoryInterface;
use Modules\Finance\Domain\Entities\PayoutReconciliationItem;
use Modules\Finance\Infrastructure\Models\PayoutReconciliationItemModel;

/**
 * payout_reconciliation_items database repository (FIN-006).
 *
 * @covers FIN-006
 */
final class DatabasePayoutReconciliationItemRepository implements PayoutReconciliationItemRepositoryInterface
{
    private const COLUMNS = 'id, payout_transaction_id, expected_minor, observed_minor, currency, source, observed_ref, status, created_at';

    public function __construct(
        private readonly PayoutReconciliationItemModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insert(PayoutReconciliationItem $item): int
    {
        $builder = $this->model->builder();
        $builder->insert([
            'payout_transaction_id' => $item->payoutTransactionId,
            'expected_minor'       => $item->expectedMinor,
            'observed_minor'       => $item->observedMinor,
            'currency'             => $item->currency,
            'source'               => $item->source,
            'observed_ref'         => $item->observedRef,
            'status'               => $item->status,
            'created_at'           => $item->createdAt?->format('Y-m-d H:i:s') ?? $this->clock->nowString(),
        ]);

        return (int) $this->model->db->insertID();
    }

    public function find(int $id): ?PayoutReconciliationItem
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? PayoutReconciliationItem::fromRow($row) : null;
    }

    public function updateObservation(PayoutReconciliationItem $item): void
    {
        $this->model->builder()
            ->where('id', $item->id)
            ->update([
                'observed_minor' => $item->observedMinor,
                'observed_ref'   => $item->observedRef,
                'status'         => $item->status,
            ]);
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

        $items = array_map(static fn (array $row): PayoutReconciliationItem => PayoutReconciliationItem::fromRow($row), $rows);

        return new PageResult($items, $page->page, $page->perPage, $total);
    }
}
