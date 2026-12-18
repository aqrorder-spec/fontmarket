<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Repositories;

use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Infrastructure\Models\RefundModel;

/**
 * CI4 implementation of the refund repository (PAY-007; PRD §10.7
 * refunds).
 *
 * Explicit projections everywhere; the ONLY post-insert mutation is
 * updateStatus (status + provider_refund_id + processed_at), guarded by
 * TransitionGuard in the calling application command. Refund rows are
 * never deleted and never touch the original payment transaction row.
 *
 * @covers PAY-007
 */
final class DatabaseRefundRepository implements RefundRepositoryInterface
{
    /** Entity-hydration projection (full row). */
    private const PROJECTION = 'id, refund_ref, payment_transaction_id, order_id, amount_minor, currency, '
        . 'reason, status, provider_refund_id, actor_id, created_at, updated_at, processed_at';

    public function __construct(
        private readonly RefundModel $model,
    ) {
    }

    public function insert(Refund $refund): int
    {
        $this->model->insert($refund->toInsertRow());

        return (int) $this->model->getInsertID();
    }

    public function find(int $refundId): ?Refund
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('id', $refundId)->limit(1)->get()->getRowArray(),
        );
    }

    public function findByReference(string $refundRef): ?Refund
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('refund_ref', $refundRef)->limit(1)->get()->getRowArray(),
        );
    }

    /** @return list<Refund> */
    public function listForOrder(int $orderId): array
    {
        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->where('order_id', $orderId)
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): Refund => Refund::fromRow($row), $rows);
    }

    public function updateStatus(
        int $refundId,
        RefundStatus $to,
        ?string $providerRefundId,
        ?string $processedAt,
    ): void {
        $data = ['status' => $to->value];

        if ($providerRefundId !== null) {
            $data['provider_refund_id'] = $providerRefundId;
        }

        if ($processedAt !== null) {
            $data['processed_at'] = $processedAt;
        }

        $this->model->update($refundId, $data);
    }

    // ------------------------------------------------------------------
    // Shared query helpers
    // ------------------------------------------------------------------

    /**
     * Fresh query builder off the model (no shared state between calls).
     */
    private function builder(): \CodeIgniter\Database\BaseBuilder
    {
        return $this->model->builder();
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function hydrate(?array $row): ?Refund
    {
        return $row === null ? null : Refund::fromRow($row);
    }
}
