<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetCleanupJob;

/**
 * In-memory cleanup-job ledger double (S3-M09 lanes).
 *
 * @covers S3-M09
 */
final class FakeCleanupJobRepository implements AssetCleanupJobRepositoryInterface
{
    /** @var array<int, AssetCleanupJob> */
    public array $rows = [];

    private int $nextId = 1;

    public function enqueueIfAbsent(string $jobKind, string $objectKey, string $reason): AssetCleanupJob
    {
        foreach ($this->rows as $row) {
            if ($row->jobKind === $jobKind && $row->objectKey === $objectKey) {
                return $row;
            }
        }

        $job = new AssetCleanupJob(
            $this->nextId++,
            $jobKind,
            $objectKey,
            \Modules\Asset\Domain\Enums\CleanupJobStatus::PENDING,
            0,
            $reason,
            '2026-12-18 10:00:00',
            '2026-12-18 10:00:00',
            '2026-12-18 10:00:00',
        );
        $this->rows[(int) $job->id] = $job;

        return $job;
    }

    public function findDueBatch(int $limit): array
    {
        $due = [];

        foreach ($this->rows as $row) {
            if ($row->status !== \Modules\Asset\Domain\Enums\CleanupJobStatus::PENDING) {
                continue;
            }

            if (strtotime((string) $row->nextAttemptAt ?? '2026-12-18 10:00:00') <= strtotime('2026-12-18 10:00:00')) {
                $due[] = $row;
            }
        }

        return array_slice($due, 0, $limit);
    }

    public function save(AssetCleanupJob $job): AssetCleanupJob
    {
        $this->rows[(int) $job->id] = $job;

        return $job;
    }

    public function findFor(string $jobKind, string $objectKey): ?AssetCleanupJob
    {
        foreach ($this->rows as $row) {
            if ($row->jobKind === $jobKind && $row->objectKey === $objectKey) {
                return $row;
            }
        }

        return null;
    }

    /** @return array<string, int> */
    public function countByStatus(): array
    {
        $counts = [];

        foreach ($this->rows as $row) {
            $counts[$row->status->value] = ($counts[$row->status->value] ?? 0) + 1;
        }

        return $counts;
    }

    /** @return list<AssetCleanupJob> */
    public function all(): array
    {
        return array_values($this->rows);
    }
}
