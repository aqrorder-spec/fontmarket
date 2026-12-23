<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Infrastructure\Models\PaymentAttemptModel;

/**
 * CI4 implementation of the payment attempt repository (PAY-001/PAY-002;
 * PRD §10.7 payment_attempts).
 *
 * Every read uses an EXPLICIT column projection (no SELECT * on known
 * read paths) with deterministic order. The ONLY post-insert mutation is
 * updateStatus() (status column) — money and identity columns have no
 * write path here.
 *
 * @covers PAY-001 PAY-002 PAY-006
 */
final class DatabasePaymentAttemptRepository implements PaymentAttemptRepositoryInterface
{
    /** Entity-hydration projection (full row). */
    private const PROJECTION = 'id, attempt_ref, order_id, provider, provider_reference, amount_minor, currency, status, '
        . 'redirect_url, return_url, cancel_url, idempotency_key, created_at, updated_at, expires_at';

    /** Listing projection (summaries need the identity/status/money core only). */
    private const LIST_PROJECTION = 'id, attempt_ref, order_id, provider, status, amount_minor, currency, created_at, expires_at';

    public function __construct(
        private readonly PaymentAttemptModel $model,
    ) {
    }

    public function insert(PaymentAttempt $attempt): int
    {
        $this->model->insert($attempt->toInsertRow());

        return (int) $this->model->getInsertID();
    }

    public function find(int $attemptId): ?PaymentAttempt
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('id', $attemptId)->limit(1)->get()->getRowArray(),
        );
    }

    public function findByReference(string $attemptRef): ?PaymentAttempt
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('attempt_ref', $attemptRef)->limit(1)->get()->getRowArray(),
        );
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?PaymentAttempt
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('idempotency_key', $idempotencyKey)->limit(1)->get()->getRowArray(),
        );
    }

    public function latestForOrder(int $orderId): ?PaymentAttempt
    {
        return $this->hydrate(
            $this->builder()
                ->select(self::PROJECTION)
                ->where('order_id', $orderId)
                ->orderBy('id', 'DESC')
                ->limit(1)
                ->get()
                ->getRowArray(),
        );
    }

    /** @return list<PaymentAttempt> */
    public function listForOrder(int $orderId): array
    {
        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->where('order_id', $orderId)
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): PaymentAttempt => PaymentAttempt::fromRow($row), $rows);
    }

    public function updateStatus(int $attemptId, PaymentAttemptStatus $to): void
    {
        $this->model->update($attemptId, ['status' => $to->value]);
    }

    /**
     * F-01 session-record write (conditional single-writer): the UPDATE
     * carries `provider_reference IS NULL` in its WHERE clause, so the
     * FIRST writer of the provider session wins and every later
     * re-open/recovery retry re-reads the winner's row instead of
     * duplicating the write. affectedRows === 1 identifies the winner
     * (the caller then appends the outbox event + audit row in the same
     * transaction; the loser must not).
     *
     * MUST run inside the caller's open transaction.
     */
    public function recordSession(
        int $attemptId,
        string $providerReference,
        string $redirectUrl,
        string $expiresAt,
    ): bool {
        $this->builder()
            ->where('id', $attemptId)
            ->where('provider_reference IS NULL')
            ->set('provider_reference', $providerReference)
            ->set('redirect_url', $redirectUrl)
            ->set('expires_at', $expiresAt)
            ->set('updated_at', date('Y-m-d H:i:s'))
            ->update();

        return $this->model->db()->affectedRows() === 1;
    }

    /**
     * Settlement serialization point (session-19, F-10): MySQL/InnoDB
     * executes the projection SELECT with FOR UPDATE — the attempt row
     * stays locked until the caller's transaction ends, and every other
     * settlement writer (webhook, second worker) blocks on it. The
     * compiled-select + suffix route keeps the WHERE/limit shape inside
     * the builder's escaping. Non-MySQLi drivers (the SQLite test lane,
     * whose file-level serialization already orders concurrent writers)
     * take the plain in-transaction re-read.
     */
    public function lockForUpdate(int $attemptId): ?PaymentAttempt
    {
        $db = $this->model->db();

        if ($db->DBDriver !== 'MySQLi') {
            return $this->find($attemptId);
        }

        $compiled = $this->builder()
            ->select(self::PROJECTION)
            ->where('id', $attemptId)
            ->limit(1)
            ->getCompiledSelect();

        $row = $db->query($compiled . ' FOR UPDATE')->getRowArray();

        return $row === null ? null : PaymentAttempt::fromRow($row);
    }

    /** @return list<PaymentAttempt> */
    public function listReconcilableOlderThan(string $cutoffDatetime, int $limit): array
    {
        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->whereIn('status', [
                PaymentAttemptStatus::INITIATED->value,
                PaymentAttemptStatus::REDIRECTED->value,
                PaymentAttemptStatus::SUCCEEDED->value,
            ])
            ->where('created_at <', $cutoffDatetime)
            ->orderBy('created_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): PaymentAttempt => PaymentAttempt::fromRow($row), $rows);
    }

    /**
     * @param array{status?: ?string, provider?: ?string, orderId?: ?int} $filters
     *
     * @return PageResult<array<string, mixed>>
     */
    public function listAttempts(array $filters, PageRequest $page): PageResult
    {
        $countBuilder = $this->model->builder();
        $this->applyFilters($countBuilder, $filters);

        $total = $countBuilder->countAllResults();

        $builder = $this->builder()->select(self::LIST_PROJECTION);
        $this->applyFilters($builder, $filters);

        $rows = $builder
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        return new PageResult($rows, $page->page, $page->perPage, $total);
    }

    // ------------------------------------------------------------------
    // Shared query helpers
    // ------------------------------------------------------------------

    /**
     * Filter application shared by count + row builders (status/provider
     * values are validated by the calling application query).
     *
     * @param array{status?: ?string, provider?: ?string, orderId?: ?int} $filters
     */
    private function applyFilters(\CodeIgniter\Database\BaseBuilder $builder, array $filters): void
    {
        if (! empty($filters['status'])) {
            $builder->where('status', (string) $filters['status']);
        }

        if (! empty($filters['provider'])) {
            $builder->where('provider', (string) $filters['provider']);
        }

        if (! empty($filters['orderId'])) {
            $builder->where('order_id', (int) $filters['orderId']);
        }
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
    private function hydrate(?array $row): ?PaymentAttempt
    {
        return $row === null ? null : PaymentAttempt::fromRow($row);
    }
}
