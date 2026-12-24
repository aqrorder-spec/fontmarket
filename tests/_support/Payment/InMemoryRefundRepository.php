<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\RefundStatus;

/**
 * In-memory refund repository (Payment module test lanes): array
 * storage satisfying the domain repository contract (unit lane).
 * The cumulative reservation SUM mirrors the database aggregate.
 */
final class InMemoryRefundRepository implements RefundRepositoryInterface
{
    /** @var array<int, Refund> refund id => row */
    public array $rows = [];

    private int $nextId = 1;

    public function insert(Refund $refund): int
    {
        $id = $this->nextId++;

        $this->rows[$id] = Refund::fromRow(
            $refund->toInsertRow() + [
                'id'         => $id,
                'created_at' => '2026-12-18 12:00:00',
                'updated_at' => '2026-12-18 12:00:00',
            ],
        );

        return $id;
    }

    public function find(int $refundId): ?Refund
    {
        return $this->rows[$refundId] ?? null;
    }

    public function findByReference(string $refundRef): ?Refund
    {
        foreach ($this->rows as $refund) {
            if ($refund->refundRef === $refundRef) {
                return $refund;
            }
        }

        return null;
    }

    public function findByProviderRefundId(string $provider, string $providerRefundId): ?Refund
    {
        foreach ($this->rows as $refund) {
            if ($refund->provider === $provider && $refund->providerRefundId === $providerRefundId) {
                return $refund;
            }
        }

        return null;
    }

    /** @return list<Refund> */
    public function listForOrder(int $orderId): array
    {
        $scoped = [];

        foreach ($this->rows as $refund) {
            if ($refund->orderId === $orderId) {
                $scoped[] = $refund;
            }
        }

        return array_reverse($scoped);
    }

    /**
     * F-04 (financial P0 wave): the OPEN refund reservations of a
     * payment transaction (requested|approved), oldest first — the
     * webhook lane's convergence lookup.
     *
     * @return list<\Modules\Payment\Domain\Entities\Refund>
     */
    public function findOpenForTransaction(int $paymentTransactionId): array
    {
        $open = array_values(array_filter(
            $this->rows,
            static fn (\Modules\Payment\Domain\Entities\Refund $refund): bool =>
                (int) $refund->paymentTransactionId === $paymentTransactionId
                && in_array($refund->statusValue(), ['requested', 'approved'], true),
        ));

        usort($open, static fn ($a, $b): int => ($a->id ?? 0) <=> ($b->id ?? 0));

        return $open;
    }

    public function refundedTotalMinorFor(int $paymentTransactionId): int
    {
        $reserved = 0;

        foreach ($this->rows as $refund) {
            if ($refund->paymentTransactionId === $paymentTransactionId
                && $refund->status !== RefundStatus::REJECTED
            ) {
                $reserved += $refund->amountMinor;
            }
        }

        return $reserved;
    }

    public function updateStatus(
        int $refundId,
        RefundStatus $to,
        ?string $providerRefundId,
        ?string $processedAt,
    ): void {
        $refund = $this->rows[$refundId] ?? null;

        if ($refund === null) {
            return;
        }

        $this->rows[$refundId] = $refund->withStatus($to, $providerRefundId, $processedAt);
    }

    /**
     * P1-RF-02 follow-up: unit-lane stand-in for the identity-locking read
     * (the in-memory lane has no row locks — the MySQL concurrency lane
     * carries the FOR UPDATE proof); advisory read inside the caller's
     * boundary is the best available anchor here.
     */
    public function lockByReference(string $refundRef): ?Refund
    {
        return $this->findByReference($refundRef);
    }

    public function updateRetryMetadata(
        int $refundId,
        ?string $firstProviderRequestAt,
        int $retryAttempts,
        ?string $lastAttemptAt,
        ?string $retryLeaseToken,
        ?string $retryLeaseExpiresAt,
    ): void {
        $refund = $this->rows[$refundId] ?? null;

        if ($refund === null) {
            return;
        }

        // write-once first-provider-request anchor: never reset once set
        // (resetting would renew a provider retention window).
        $first = $refund->firstProviderRequestAt ?? $firstProviderRequestAt;

        $this->rows[$refundId] = $refund->withRetryMetadata(
            $first,
            $retryAttempts,
            $lastAttemptAt,
            $retryLeaseToken,
            $retryLeaseExpiresAt,
        );
    }

    public function recordProviderRefundId(int $refundId, string $providerRefundId): void
    {
        $refund = $this->rows[$refundId] ?? null;

        if ($refund === null) {
            return;
        }

        $this->rows[$refundId] = Refund::fromRow(
            array_merge($refund->toArray(), ['provider_refund_id' => $providerRefundId]),
        );
    }

    /**
     * P1-FIN-RR-01: unit-lane mirror of the compare-and-set release —
     * clears ONLY the lease columns and only while the stored token
     * matches; zero-affected-row semantics = false (stale claim).
     */
    public function releaseLeaseIfOwned(int $refundId, string $expectedToken): bool
    {
        $refund = $this->rows[$refundId] ?? null;

        if ($refund === null || $refund->retryLeaseToken === null || $refund->retryLeaseToken !== $expectedToken) {
            return false;
        }

        $this->rows[$refundId] = Refund::fromRow(array_merge($refund->toArray(), [
            'retry_lease_token'       => null,
            'retry_lease_expires_at' => null,
        ]));

        return true;
    }

    /** @return list<Refund> */
    public function listOpenForReconciliation(int $limit): array
    {
        $open = array_values(array_filter(
            $this->rows,
            static fn (Refund $refund): bool =>
                in_array($refund->statusValue(), ['requested', 'approved'], true),
        ));

        usort($open, static fn (Refund $a, Refund $b): int => ($a->id ?? 0) <=> ($b->id ?? 0));

        return array_slice($open, 0, $limit);
    }
}
