<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Infrastructure\Models\PaymentTransactionModel;

/**
 * CI4 implementation of the payment transaction repository
 * (PAY-003/PAY-004; PRD §10.7 payment_transactions).
 *
 * Explicit projections everywhere; the ONLY post-insert mutations are
 * markVerified/markFailed (status + provider_txn_id + verified_at on
 * the verified path), both guarded by TransitionGuard in the calling
 * application command. created_at is stamped from the Clock
 * (insert-only child model).
 *
 * The row carries its provider since ADR-0028 (audit DB-PAY-001): the
 * composite UNIQUE (provider, provider_txn_id) backs the identity per
 * provider; the provider-scoped findByProviderTxnId lookup is its
 * physical basis (and the attempt row remains the canonical provider
 * source for inserts).
 *
 * @covers PAY-003 PAY-004 PAY-007
 */
final class DatabasePaymentTransactionRepository implements PaymentTransactionRepositoryInterface
{
    /** Entity-hydration projection (full row). */
    private const PROJECTION = 'id, attempt_id, provider, provider_txn_id, provider_event_id, order_id, '
        . 'amount_minor, currency, status, verified_at, created_at';

    public function __construct(
        private readonly PaymentTransactionModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insert(PaymentTransaction $transaction): int
    {
        $row = $transaction->toInsertRow();
        $row['created_at'] = $this->clock->nowString();

        $this->model->insert($row);

        return (int) $this->model->getInsertID();
    }

    public function find(int $transactionId): ?PaymentTransaction
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('id', $transactionId)->limit(1)->get()->getRowArray(),
        );
    }

    public function findForAttempt(int $attemptId): ?PaymentTransaction
    {
        return $this->hydrate(
            $this->builder()
                ->select(self::PROJECTION)
                ->where('attempt_id', $attemptId)
                ->orderBy('id', 'DESC')
                ->limit(1)
                ->get()
                ->getRowArray(),
        );
    }

    public function findByProviderTxnId(string $provider, string $providerTxnId): ?PaymentTransaction
    {
        return $this->hydrate(
            $this->builder()
                ->select(self::PROJECTION)
                ->where('provider', $provider)
                ->where('provider_txn_id', $providerTxnId)
                ->orderBy('id', 'DESC')
                ->limit(1)
                ->get()
                ->getRowArray(),
        );
    }

    public function findVerifiedForOrder(int $orderId): ?PaymentTransaction
    {
        return $this->hydrate(
            $this->builder()
                ->select(self::PROJECTION)
                ->where('order_id', $orderId)
                ->where('status', PaymentTransactionStatus::VERIFIED->value)
                ->orderBy('id', 'DESC')
                ->limit(1)
                ->get()
                ->getRowArray(),
        );
    }

    public function findVerifiedForAttempt(int $attemptId): ?PaymentTransaction
    {
        return $this->hydrate(
            $this->builder()
                ->select(self::PROJECTION)
                ->where('attempt_id', $attemptId)
                ->where('status', PaymentTransactionStatus::VERIFIED->value)
                ->orderBy('id', 'DESC')
                ->limit(1)
                ->get()
                ->getRowArray(),
        );
    }

    /**
     * F-04 refund-cap serialization anchor (mirrors the attempt-row lock
     * pattern): MySQL/InnoDB executes the projection SELECT with
     * FOR UPDATE — every refund entry point (manual command, refund
     * webhook) blocks here until the concurrent refund writer commits,
     * then re-reads the cumulative refunded/reserved total against the
     * canonical state. Non-MySQLi drivers (the SQLite test lane) take
     * the plain in-transaction re-read.
     */
    public function lockForUpdate(int $transactionId): ?PaymentTransaction
    {
        $db = $this->model->db();

        if ($db->DBDriver !== 'MySQLi') {
            return $this->find($transactionId);
        }

        $compiled = $this->builder()
            ->select(self::PROJECTION)
            ->where('id', $transactionId)
            ->limit(1)
            ->getCompiledSelect();

        $row = $db->query($compiled . ' FOR UPDATE')->getRowArray();

        return $row === null ? null : \Modules\Payment\Domain\Entities\PaymentTransaction::fromRow($row);
    }

    public function markVerified(int $transactionId, string $providerTxnId, string $verifiedAt): void
    {
        $this->model->update($transactionId, [
            'status'          => PaymentTransactionStatus::VERIFIED->value,
            'provider_txn_id' => $providerTxnId,
            'verified_at'     => $verifiedAt,
        ]);
    }

    public function markFailed(int $transactionId): void
    {
        $this->model->update($transactionId, [
            'status' => PaymentTransactionStatus::FAILED->value,
        ]);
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
    private function hydrate(?array $row): ?PaymentTransaction
    {
        return $row === null ? null : PaymentTransaction::fromRow($row);
    }
}
