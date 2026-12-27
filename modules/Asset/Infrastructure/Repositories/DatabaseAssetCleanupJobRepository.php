<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetCleanupJob;
use Modules\Asset\Domain\Enums\CleanupJobStatus;
use Modules\Asset\Infrastructure\Models\AssetCleanupJobsModel;

/**
 * CI4 query-builder repository for asset_cleanup_jobs (S3-M09 /
 * AST-S3-07). enqueueIfAbsent is conditional-insert semantics (the
 * unique (job_kind, object_key) key); findDueBatch selects the
 * pending rows whose backoff window elapsed (oldest-first).
 *
 * @covers S3-M09
 */
final class DatabaseAssetCleanupJobRepository implements AssetCleanupJobRepositoryInterface
{
    private const PROJECTION = 'id, job_kind, object_key, status, attempts, last_error, next_attempt_at, created_at, updated_at';

    public function __construct(
        private readonly AssetCleanupJobsModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function enqueueIfAbsent(string $jobKind, string $objectKey, string $reason): AssetCleanupJob
    {
        $existing = $this->findFor($jobKind, $objectKey);

        if ($existing !== null) {
            return $existing;
        }

        try {
            $this->model->insert([
                'job_kind'        => $jobKind,
                'object_key'      => $objectKey,
                'status'          => CleanupJobStatus::PENDING->value,
                'attempts'        => 0,
                'last_error'      => AssetCleanupJob::redactError($reason),
                'next_attempt_at' => $this->clock->nowString(),
                'created_at'      => $this->clock->nowString(),
                'updated_at'      => $this->clock->nowString(),
            ], true);
        } catch (\Throwable) {
            // The unique raced us: another worker enqueued the same
            // (kind, key) — idempotent by contract, return the winner.
        }

        return $this->findFor($jobKind, $objectKey)
            ?? throw new \RuntimeException('Enqueued cleanup job could not be re-read.');
    }

    public function findDueBatch(int $limit): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('status', CleanupJobStatus::PENDING->value)
            ->where('next_attempt_at <=', $this->clock->nowString())
            ->orderBy('id', 'ASC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): AssetCleanupJob => AssetCleanupJob::fromRow($row), $rows);
    }

    public function save(AssetCleanupJob $job): AssetCleanupJob
    {
        if ($job->id === null) {
            throw new \RuntimeException('A cleanup job update requires a persisted row id.');
        }

        $this->model->builder()
            ->where('id', $job->id)
            ->update($job->toRow() + ['updated_at' => $this->clock->nowString()]);

        return $this->findFor($job->jobKind, $job->objectKey)
            ?? throw new \RuntimeException('Updated cleanup job could not be re-read.');
    }

    public function findFor(string $jobKind, string $objectKey): ?AssetCleanupJob
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('job_kind', $jobKind)
            ->where('object_key', $objectKey)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetCleanupJob::fromRow($row);
    }

    public function findReadyVersionIds(int $limit): array
    {
        $db      = $this->model->db();
        $versions = $db->escapeIdentifiers($db->DBPrefix . 'asset_versions');

        $rows = $db->query(
            'SELECT v.id AS version_id FROM ' . $versions . ' v'
            . ' WHERE v.status = ? ORDER BY v.id ASC LIMIT ' . max(1, $limit),
            ['ready'],
        )->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['version_id'], $rows);
    }

    public function countByStatus(): array
    {
        $rows = $this->model->builder()
            ->select('status, COUNT(*) AS n')
            ->groupBy('status')
            ->get()
            ->getResultArray();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }
}
