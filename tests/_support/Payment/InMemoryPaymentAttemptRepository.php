<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;

/**
 * In-memory payment attempt repository (Payment module test lanes):
 * satisfies the domain repository contract with array storage so
 * command tests never touch a database (unit lane per
 * CONVENTIONS.md).
 */
final class InMemoryPaymentAttemptRepository implements PaymentAttemptRepositoryInterface
{
    /** @var array<int, PaymentAttempt> attempt id => stored attempt */
    public array $rows = [];

    /** Session-19 failure-injection seam: throw on updateStatus (F-09 lane). */
    public bool $failOnUpdateStatus = false;

    /**
     * F-01 lane support: when true, recordSession() answers FALSE without
     * writing — simulating a database whose transaction rolled back the
     * effects (the in-memory fake cannot roll back, so the lane scripts
     * the post-rollback shape instead).
     */
    public bool $suppressRecordSession = false;

    private int $nextId = 1;

    public function insert(PaymentAttempt $attempt): int
    {
        $id = $this->nextId++;

        $this->rows[$id] = PaymentAttempt::fromRow(
            $attempt->toInsertRow() + [
                'id'         => $id,
                'created_at' => '2026-12-18 12:00:00',
                'updated_at' => '2026-12-18 12:00:00',
            ],
        );

        return $id;
    }

    public function find(int $attemptId): ?PaymentAttempt
    {
        return $this->rows[$attemptId] ?? null;
    }

    public function findByReference(string $attemptRef): ?PaymentAttempt
    {
        foreach ($this->rows as $attempt) {
            if ($attempt->attemptRef === $attemptRef) {
                return $attempt;
            }
        }

        return null;
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?PaymentAttempt
    {
        foreach ($this->rows as $attempt) {
            if ($attempt->idempotencyKey === $idempotencyKey) {
                return $attempt;
            }
        }

        return null;
    }

    public function latestForOrder(int $orderId): ?PaymentAttempt
    {
        $latest = null;

        foreach ($this->rows as $attempt) {
            if ($attempt->orderId === $orderId && ($latest === null || $attempt->id > $latest->id)) {
                $latest = $attempt;
            }
        }

        return $latest;
    }

    public function listForOrder(int $orderId): array
    {
        $scoped = [];

        foreach ($this->rows as $attempt) {
            if ($attempt->orderId === $orderId) {
                $scoped[] = $attempt;
            }
        }

        return array_reverse($scoped);
    }

    public function updateStatus(int $attemptId, PaymentAttemptStatus $to): void
    {
        $attempt = $this->rows[$attemptId] ?? null;

        if ($attempt === null) {
            return;
        }

        if (($this->failOnUpdateStatus ?? false) === true) {
            throw new \RuntimeException('scripted attempt update failure');
        }

        $this->rows[$attemptId] = $attempt->withStatus($to);
    }

    /**
     * F-01 conditional single-writer session record: only a row whose
     * provider_reference is still NULL is written; the return reports
     * whether THIS call was the writer. In-memory mirror of the
     * Database repository's affected-rows discipline.
     */
    public function recordSession(
        int $attemptId,
        string $providerReference,
        string $redirectUrl,
        string $expiresAt,
    ): bool {
        $attempt = $this->rows[$attemptId] ?? null;

        if ($attempt === null || $attempt->providerReference !== null) {
            return false;
        }

        if ($this->suppressRecordSession) {
            return false;
        }

        $row = $attempt->toInsertRow();

        $row['provider_reference'] = $providerReference;
        $row['redirect_url']        = $redirectUrl;
        $row['expires_at']          = $expiresAt;

        $this->rows[$attemptId] = PaymentAttempt::fromRow($row + [
            'id'         => $attemptId,
            'created_at' => $attempt->createdAt,
            'updated_at' => '2026-12-18 12:00:00',
        ]);

        return true;
    }

    /**
     * In-memory lane (session-19, F-10): no physical row lock exists to
     * take — the re-read inside the caller's transaction is the whole
     * protocol here; the Database repository takes the real InnoDB
     * FOR UPDATE lock.
     */
    /** PAY-003 lane support: fires between "lock" and the returned
     * re-read — simulating a parallel writer's commit landing exactly at
     * the lock boundary. @var Closure|null id => void */
    public $onLockHook = null;

    public function lockForUpdate(int $attemptId): ?PaymentAttempt
    {
        if ($this->onLockHook !== null) {
            ($this->onLockHook)($attemptId);
        }

        return $this->find($attemptId);
    }

    public function listReconcilableOlderThan(string $cutoffDatetime, int $limit): array
    {
        $scoped = array_values(array_filter(
            $this->rows,
            static fn (PaymentAttempt $attempt): bool => $attempt->status->isReconcilable()
                && ($attempt->createdAt ?? '') < $cutoffDatetime,
        ));

        usort($scoped, static fn (PaymentAttempt $a, PaymentAttempt $b): int => ($a->id ?? 0) <=> ($b->id ?? 0));

        return array_slice($scoped, 0, $limit);
    }

    public function listAttempts(array $filters, PageRequest $page): PageResult
    {
        $scoped = array_values(array_filter(
            $this->rows,
            static fn (PaymentAttempt $attempt): bool => (empty($filters['status']) || $attempt->statusValue() === $filters['status'])
                && (empty($filters['provider']) || $attempt->provider === $filters['provider'])
                && (empty($filters['orderId']) || $attempt->orderId === (int) $filters['orderId']),
        ));

        usort($scoped, static fn (PaymentAttempt $a, PaymentAttempt $b): int => ($b->id ?? 0) <=> ($a->id ?? 0));

        $total  = count($scoped);
        $window = array_slice($scoped, $page->offset(), $page->perPage);

        return new PageResult(
            array_map(static fn (PaymentAttempt $attempt): array => $attempt->toArray(), $window),
            $page->page,
            $page->perPage,
            $total,
        );
    }
}
