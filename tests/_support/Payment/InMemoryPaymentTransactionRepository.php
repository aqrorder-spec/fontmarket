<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;

/**
 * In-memory payment transaction repository (Payment module test lanes):
 * array storage satisfying the domain repository contract (unit lane).
 */
final class InMemoryPaymentTransactionRepository implements PaymentTransactionRepositoryInterface
{
    /** @var array<int, PaymentTransaction> transaction id => row */
    public array $rows = [];

    /** Session-19 failure-injection seam: throw on insert (F-09 lane). */
    public bool $failOnInsert = false;

    private int $nextId = 1;

    public function insert(PaymentTransaction $transaction): int
    {
        if ($this->failOnInsert) {
            throw new \RuntimeException('scripted transaction insert failure');
        }

        $id = $this->nextId++;

        $this->rows[$id] = PaymentTransaction::fromRow(
            $transaction->toInsertRow() + [
                'id'         => $id,
                'created_at' => '2026-12-18 12:00:00',
            ],
        );

        return $id;
    }

    public function find(int $transactionId): ?PaymentTransaction
    {
        return $this->rows[$transactionId] ?? null;
    }

    public function findForAttempt(int $attemptId): ?PaymentTransaction
    {
        $latest = null;

        foreach ($this->rows as $transaction) {
            if ($transaction->attemptId === $attemptId && ($latest === null || $transaction->id > $latest->id)) {
                $latest = $transaction;
            }
        }

        return $latest;
    }

    public function findByProviderTxnId(string $provider, string $providerTxnId): ?PaymentTransaction
    {
        foreach ($this->rows as $transaction) {
            if ($transaction->provider === $provider && $transaction->providerTxnId === $providerTxnId) {
                return $transaction;
            }
        }

        return null;
    }

    public function findVerifiedForOrder(int $orderId): ?PaymentTransaction
    {
        $latest = null;

        foreach ($this->rows as $transaction) {
            if (
                $transaction->orderId === $orderId
                && $transaction->status === PaymentTransactionStatus::VERIFIED
                && ($latest === null || $transaction->id > $latest->id)
            ) {
                $latest = $transaction;
            }
        }

        return $latest;
    }

    /**
     * F-04 lane support: no physical row lock exists in-memory — the
     * re-read inside the caller's transaction is the whole protocol
     * here (the Database repository takes the real InnoDB FOR UPDATE).
     */
    public function lockForUpdate(int $transactionId): ?PaymentTransaction
    {
        return $this->find($transactionId);
    }

    public function findVerifiedForAttempt(int $attemptId): ?PaymentTransaction
    {
        $latest = null;

        foreach ($this->rows as $transaction) {
            if (
                $transaction->attemptId === $attemptId
                && $transaction->status === PaymentTransactionStatus::VERIFIED
                && ($latest === null || $transaction->id > $latest->id)
            ) {
                $latest = $transaction;
            }
        }

        return $latest;
    }

    public function markVerified(int $transactionId, string $providerTxnId, string $verifiedAt): void
    {
        $transaction = $this->rows[$transactionId] ?? null;

        if ($transaction === null) {
            return;
        }

        $this->rows[$transactionId] = PaymentTransaction::fromRow(array_merge($transaction->toInsertRow(), [
            'id'              => $transactionId,
            'created_at'      => $transaction->createdAt,
            'provider_txn_id' => $providerTxnId,
            'verified_at'     => $verifiedAt,
            'status'          => PaymentTransactionStatus::VERIFIED->value,
        ]));
    }

    public function markFailed(int $transactionId): void
    {
        $transaction = $this->rows[$transactionId] ?? null;

        if ($transaction === null) {
            return;
        }

        $this->rows[$transactionId] = $transaction->withStatus(PaymentTransactionStatus::FAILED);
    }
}
