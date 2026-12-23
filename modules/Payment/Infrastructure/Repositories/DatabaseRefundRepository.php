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
 * refundedTotalMinorFor (audit PAY-002, wave 3): the cumulative-refund
 * reservation SUM backing the command-layer bound; the composite
 * UNIQUE (provider, provider_refund_id) backs provider-side refund
 * idempotency under webhook replay races.
 *
 * @covers PAY-002 PAY-007
 */
final class DatabaseRefundRepository implements RefundRepositoryInterface
{
    /** Entity-hydration projection (full row). */
    private const PROJECTION = 'id, refund_ref, payment_transaction_id, order_id, amount_minor, currency, '
        . 'provider, reason, status, provider_refund_id, actor_id, created_at, updated_at, processed_at';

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

    public function findByProviderRefundId(string $provider, string $providerRefundId): ?Refund
    {
        return $this->hydrate(
            $this->builder()
                ->select(self::PROJECTION)
                ->where('provider', $provider)
                ->where('provider_refund_id', $providerRefundId)
                ->limit(1)
                ->get()
                ->getRowArray(),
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

    /**
     * Cumulative-refund reservation total (audit PAY-002, wave 3): SUM
     * over every non-rejected refund row of the verified transaction.
     * A single aggregate statement over the (payment_transaction_id)
     * lookup — runs inside the caller's open transaction so the MySQL
     * locking reads around it serialize the bound.
     */
    /**
     * F-04 (financial P0 wave): the OPEN refund reservations of a
     * payment transaction (requested|approved) — the in-flight manual
     * operations whose provider refund id is not yet recorded. The
     * webhook lane converges a provider-confirmed movement onto its
     * matching open manual operation instead of creating a competing
     * second reservation for the same money.
     *
     * @return list<\Modules\Payment\Domain\Entities\Refund> oldest first
     */
    public function findOpenForTransaction(int $paymentTransactionId): array
    {
        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->where('payment_transaction_id', $paymentTransactionId)
            ->whereIn('status', [
                \Modules\Payment\Domain\Enums\RefundStatus::REQUESTED->value,
                \Modules\Payment\Domain\Enums\RefundStatus::APPROVED->value,
            ])
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): \Modules\Payment\Domain\Entities\Refund =>
                \Modules\Payment\Domain\Entities\Refund::fromRow($row),
            $rows,
        );
    }

    public function refundedTotalMinorFor(int $paymentTransactionId): int
    {
        $row = $this->builder()
            ->select('COALESCE(SUM(amount_minor), 0) AS reserved')
            ->where('payment_transaction_id', $paymentTransactionId)
            ->where('status !=', RefundStatus::REJECTED->value)
            ->get()
            ->getRowArray();

        return (int) ($row['reserved'] ?? 0);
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
