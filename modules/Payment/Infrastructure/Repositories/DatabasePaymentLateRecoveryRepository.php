<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Repositories;

use Modules\Payment\Domain\Contracts\PaymentLateRecoveryRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentLateRecovery;
use Modules\Payment\Infrastructure\Models\PaymentLateRecoveryModel;

/**
 * CI4 implementation of the late-payment recovery case repository
 * (F-02, financial P0 wave).
 *
 * Every read uses the explicit full-row projection; insertIfAbsent and
 * resolve are CONDITIONAL single-writer writes whose affected-rows
 * result carries the winner answer (the schema UNIQUE anchors back the
 * insert idempotency under races).
 *
 * @covers F-02
 */
final class DatabasePaymentLateRecoveryRepository implements PaymentLateRecoveryRepositoryInterface
{
    private const PROJECTION = 'id, order_id, attempt_id, provider, provider_txn_id, amount_minor, currency, '
        . 'status, resolution_note, resolved_by, detected_at, resolved_at, created_at, updated_at';

    public function __construct(
        private readonly PaymentLateRecoveryModel $model,
    ) {
    }

    public function insertIfAbsent(PaymentLateRecovery $recovery): bool
    {
        try {
            $this->model->insert($recovery->toInsertRow());

            return true;
        } catch (\Throwable $collision) {
            // The schema anchors decide: a duplicate key on
            // (provider, provider_txn_id) or (attempt_id) means the case
            // already exists — the idempotent answer, not an error. Any
            // OTHER failure (connection, constraint beyond the anchors)
            // must propagate — never mask a real write failure.
            $error = $collision->getMessage();

            $isAnchorCollision = str_contains($error, 'payment_late_recoveries')
                && (str_contains($error, 'uk_payment_late_recoveries')
                    || str_contains($error, 'provider_txn_id')
                    || str_contains($error, 'attempt_id')
                    || str_contains($error, 'UNIQUE'));

            if (! $isAnchorCollision) {
                throw $collision;
            }

            return false;
        }
    }

    public function findForAttempt(int $attemptId): ?PaymentLateRecovery
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('attempt_id', $attemptId)->limit(1)->get()->getRowArray(),
        );
    }

    public function findByProviderTxn(string $provider, string $providerTxnId): ?PaymentLateRecovery
    {
        return $this->hydrate(
            $this->builder()
                ->select(self::PROJECTION)
                ->where('provider', $provider)
                ->where('provider_txn_id', $providerTxnId)
                ->limit(1)
                ->get()
                ->getRowArray(),
        );
    }

    /** @return list<PaymentLateRecovery> */
    public function listOpen(int $limit): array
    {
        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->where('status', PaymentLateRecovery::STATUS_OPEN)
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): PaymentLateRecovery => PaymentLateRecovery::fromRow($row), $rows);
    }

    public function resolve(int $recoveryId, string $resolutionNote, int $resolvedBy, string $resolvedAt): bool
    {
        $this->builder()
            ->where('id', $recoveryId)
            ->where('status', PaymentLateRecovery::STATUS_OPEN)
            ->set('status', PaymentLateRecovery::STATUS_RESOLVED)
            ->set('resolution_note', substr($resolutionNote, 0, 500))
            ->set('resolved_by', $resolvedBy)
            ->set('resolved_at', $resolvedAt)
            ->set('updated_at', date('Y-m-d H:i:s'))
            ->update();

        return $this->model->db()->affectedRows() === 1;
    }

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
    private function hydrate(?array $row): ?PaymentLateRecovery
    {
        return $row === null ? null : PaymentLateRecovery::fromRow($row);
    }
}
