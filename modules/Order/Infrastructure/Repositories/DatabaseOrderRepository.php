<?php

declare(strict_types=1);

namespace Modules\Order\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Order\Domain\Contracts\OrderRepositoryInterface;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Entities\OrderItem;
use Modules\Order\Domain\Enums\OrderStatus;
use Modules\Order\Infrastructure\Models\OrderItemModel;
use Modules\Order\Infrastructure\Models\OrderModel;
use Throwable;

/**
 * CI4 implementation of the order repository (PAY-001; CHK-003/CHK-004).
 *
 * Every read uses an EXPLICIT column projection (PRD §27.2 rule 3 — no
 * SELECT * on known read paths) with deterministic order. Writes:
 *   - insert(): order row + item rows inside ONE database transaction
 *     (nests safely inside the PlaceOrder command's transaction via CI4
 *     depth counting);
 *   - updateStatus(): the ONLY post-insert mutation — status (+ paid_at
 *     on markPaid). Money and identity columns have no write path here
 *     (CHK-003: the committed snapshot is immutable).
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
final class DatabaseOrderRepository implements OrderRepositoryInterface
{
    /** Entity-hydration projection (full aggregate row). */
    private const PROJECTION = 'id, order_number, buyer_id, status, currency, '
        . 'subtotal_minor, discount_minor, fee_minor, tax_minor, total_minor, '
        . 'idempotency_key, commission_config_snapshot, coupon_snapshot, placed_at, paid_at, created_at, updated_at';

    /** Listing projection (summaries need the money/status/identity core only). */
    private const LIST_PROJECTION = 'orders.id, orders.order_number, orders.buyer_id, orders.status, '
        . 'orders.currency, orders.total_minor, orders.placed_at';

    /** Sort allowlist -> column map (PageRequest validates the sort key). */
    private const SORT_COLUMNS = [
        'status' => 'orders.status',
        'buyer'  => 'orders.buyer_id',
        'newest' => 'orders.placed_at',
    ];

    public function __construct(
        private readonly OrderModel $model,
        private readonly OrderItemModel $itemModel,
        private readonly Clock $clock,
    ) {
    }

    public function find(int $orderId): ?Order
    {
        /** @var Order|null $order entity via model returnType + reconstruct() seam */
        $order = $this->model->find($orderId);

        return $order instanceof Order ? $order : null;
    }

    public function findByNumber(string $orderNumber): ?Order
    {
        $row = $this->builder()
            ->select(self::PROJECTION)
            ->where('order_number', $orderNumber)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Order::fromRow($row);
    }

    public function findByNumberAndBuyer(string $orderNumber, int $buyerId): ?Order
    {
        $row = $this->builder()
            ->select(self::PROJECTION)
            ->where('order_number', $orderNumber)
            ->where('buyer_id', $buyerId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Order::fromRow($row);
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?Order
    {
        $row = $this->builder()
            ->select(self::PROJECTION)
            ->where('idempotency_key', $idempotencyKey)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Order::fromRow($row);
    }

    /**
     * Order + items atomically (CHK-003: the snapshot lands whole or not at
     * all). Item rows are stamped created_at from the Clock — the item
     * model is insert-only with useTimestamps=false.
     *
     * @param list<OrderItem> $items
     */
    public function insert(Order $order, array $items): int
    {
        // PM-RIDER-02 (PM3-CAT-08): inside the AtomicTransaction kernel —
        // a silently failed statement can never commit through the bare
        // primitive (the order row and its item lines land together or not
        // at all).
        return AtomicTransaction::run(
            'orders#' . $order->orderNumber,
            function () use ($order, $items): int {
                $this->model->insert($order->toInsertRow());

                $orderId = (int) $this->model->getInsertID();

                $rows = [];

                foreach ($items as $item) {
                    $row        = $item->toInsertRow();
                    $row['order_id']   = $orderId;
                    $row['created_at'] = $this->clock->nowString();

                    $rows[] = $row;
                }

                if ($rows !== []) {
                    $this->itemModel->insertBatch($rows);
                }

                return $orderId;
            },
        );
    }

    /**
     * The ONLY post-insert mutation (CHK-003): status, plus paid_at when
     * the caller passes one (markPaid). The model timestamp layer refreshes
     * updated_at automatically.
     */
    public function updateStatus(int $orderId, OrderStatus $expectedFrom, OrderStatus $to, ?string $paidAt = null): bool
    {
        $data = ['status' => $to->value];

        if ($paidAt !== null) {
            $data['paid_at'] = $paidAt;
        }

        // ORD-001 (wave 3): conditional transition — the UPDATE carries
        // `WHERE status = expected_from`; an order raced past the expected
        // state by a concurrent writer moves NOTHING and returns false.
        $this->builder()
            ->where('id', $orderId)
            ->where('status', $expectedFrom->value)
            ->update($data);

        return $this->model->db()->affectedRows() > 0;
    }

    public function listForBuyer(int $buyerId, PageRequest $page): PageResult
    {
        $total = $this->model->builder()
            ->where('buyer_id', $buyerId)
            ->countAllResults();

        $rows = $this->builder()
            ->select(self::LIST_PROJECTION)
            ->where('buyer_id', $buyerId)
            ->orderBy('placed_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        return new PageResult($rows, $page->page, $page->perPage, $total);
    }

    /**
     * @param array{status?: string, buyerId?: int, q?: string} $filters
     */
    public function listAll(array $filters, PageRequest $page): PageResult
    {
        $countBuilder = $this->model->builder();
        $this->applyFilters($countBuilder, $filters);

        $total = $countBuilder->countAllResults();

        $builder = $this->builder()->select(self::LIST_PROJECTION);
        $this->applyFilters($builder, $filters);

        $sort = self::SORT_COLUMNS[$page->sort] ?? self::SORT_COLUMNS['newest'];
        $direction = $sort === 'orders.placed_at' ? 'DESC' : 'ASC';

        $rows = $builder
            ->orderBy($sort, $direction)
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        return new PageResult($rows, $page->page, $page->perPage, $total);
    }

    public function listPendingPaymentOlderThan(string $cutoffDatetime): array
    {
        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->where('status', OrderStatus::PENDING_PAYMENT->value)
            ->where('placed_at <', $cutoffDatetime)
            ->orderBy('placed_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): Order => Order::fromRow($row), $rows);
    }

    public function countByStatus(string $status): int
    {
        return $this->model->builder()
            ->where('status', $status)
            ->countAllResults();
    }

    // ------------------------------------------------------------------
    // Shared query helpers
    // ------------------------------------------------------------------

    /**
     * Filter application shared by count + row builders (status validated
     * upstream by the application query).
     *
     * @param array{status?: string, buyerId?: int, q?: string} $filters
     */
    private function applyFilters(\CodeIgniter\Database\BaseBuilder $builder, array $filters): void
    {
        if (! empty($filters['status'])) {
            $builder->where('status', (string) $filters['status']);
        }

        if (! empty($filters['buyerId'])) {
            $builder->where('buyer_id', (int) $filters['buyerId']);
        }

        if (! empty($filters['q'])) {
            // Order-number prefix scan (escaped LIKE, wildcard after).
            $builder->like('order_number', (string) $filters['q'], 'after');
        }
    }

    /**
     * Fresh query builder off the model (no shared state between calls).
     */
    private function builder(): \CodeIgniter\Database\BaseBuilder
    {
        return $this->model->builder();
    }
}
