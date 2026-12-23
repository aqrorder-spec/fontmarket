<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface;
use Modules\Finance\Domain\Entities\PayoutRequest;
use Modules\Finance\Infrastructure\Models\PayoutRequestModel;

/**
 * payout_requests database repository (FIN-004/005). Only updateStatus()
 * mutates rows — every call site is a guarded use case.
 *
 * @covers FIN-004 FIN-005
 */
final class DatabasePayoutRequestRepository implements PayoutRequestRepositoryInterface
{
    private const COLUMNS = 'id, payout_ref, creator_id, amount_minor, currency, status, requested_by, approved_by, reason, provider_ref, created_at, updated_at, processed_at';

    public function __construct(
        private readonly PayoutRequestModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function find(int $id): ?PayoutRequest
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? PayoutRequest::fromRow($row) : null;
    }

    public function findByRef(string $payoutRef): ?PayoutRequest
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('payout_ref', $payoutRef)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? PayoutRequest::fromRow($row) : null;
    }

    public function insert(PayoutRequest $request): int
    {
        $now = $this->clock->nowString();

        $builder = $this->model->builder();
        $builder->insert([
            'payout_ref'   => $request->payoutRef,
            'creator_id'   => $request->creatorId,
            'amount_minor' => $request->amountMinor,
            'currency'     => $request->currency,
            'status'       => $request->status,
            'requested_by' => $request->requestedBy,
            'approved_by'  => $request->approvedBy,
            'reason'       => $request->reason,
            'provider_ref' => $request->providerRef,
            'created_at'   => $request->createdAt?->format('Y-m-d H:i:s') ?? $now,
            'updated_at'   => $request->updatedAt?->format('Y-m-d H:i:s') ?? $now,
            'processed_at' => $request->processedAt?->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->model->db->insertID();
    }

    public function updateStatus(PayoutRequest $request, string $expectedStatus): bool
    {
        // FIN-001 (wave 3): conditional transition — the UPDATE carries
        // `WHERE status = expected`; a payout raced past the expected state
        // by a concurrent worker moves NOTHING and returns false.
        $this->model->builder()
            ->where('id', $request->id)
            ->where('status', $expectedStatus)
            ->update([
                'status'       => $request->status,
                'approved_by'  => $request->approvedBy,
                'provider_ref' => $request->providerRef,
                'processed_at' => $request->processedAt?->format('Y-m-d H:i:s'),
                'updated_at'   => $this->clock->nowString(),
            ]);

        return $this->model->db->affectedRows() > 0;
    }

    /**
     * F-05 (financial P0 wave): the ACTIVE payout reservations of a
     * (creator_id, currency) pair — requested|approved SUM (the states
     * that can still result in money leaving the account).
     */
    public function activeReservedMinorFor(int $creatorId, string $currency): int
    {
        $row = $this->model->builder()
            ->select('COALESCE(SUM(amount_minor), 0) AS reserved')
            ->where('creator_id', $creatorId)
            ->where('currency', $currency)
            ->whereIn('status', [
                \Modules\Finance\Domain\Enums\PayoutRequestStatus::Requested->value,
                \Modules\Finance\Domain\Enums\PayoutRequestStatus::Approved->value,
            ])
            ->get()
            ->getRowArray();

        return (int) ($row['reserved'] ?? 0);
    }

    public function lockForUpdate(int $payoutRequestId): ?PayoutRequest
    {
        $db = $this->model->db();

        if ($db->DBDriver !== 'MySQLi') {
            return $this->find($payoutRequestId);
        }

        $compiled = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('id', $payoutRequestId)
            ->limit(1)
            ->getCompiledSelect();

        $row = $db->query($compiled . ' FOR UPDATE')->getRowArray();

        return $row === null ? null : PayoutRequest::fromRow($row);
    }

    public function listForCreator(int $creatorId, PageRequest $page): PageResult
    {
        $total = $this->model->builder()
            ->where('creator_id', $creatorId)
            ->countAllResults();

        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('creator_id', $creatorId)
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $items = array_map(static fn (array $row): PayoutRequest => PayoutRequest::fromRow($row), $rows);

        return new PageResult($items, $page->page, $page->perPage, $total);
    }

    public function listByStatus(?string $status, PageRequest $page): PageResult
    {
        // CI4's where() does NOT accept callables (a Closure key lands in
        // the where array as an offset -> TypeError). Build the optional
        // status filter explicitly per query instead.
        $hasStatus = $status !== null && $status !== '';

        $countBuilder = $this->model->builder();

        if ($hasStatus) {
            $countBuilder->where('status', $status);
        }

        $total = $countBuilder->countAllResults();

        $rowsBuilder = $this->model->builder()
            ->select(self::COLUMNS);

        if ($hasStatus) {
            $rowsBuilder->where('status', $status);
        }

        $rows = $rowsBuilder
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $items = array_map(static fn (array $row): PayoutRequest => PayoutRequest::fromRow($row), $rows);

        return new PageResult($items, $page->page, $page->perPage, $total);
    }
}
