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
            \Modules\Asset\Domain\Entities\AssetCleanupJob::redactError($reason),
            '2026-12-18 10:00:00',
            '2026-12-18 10:00:00',
            '2026-12-18 10:00:00',
        );
        $this->rows[(int) $job->id] = $job;

        return $job;
    }

    /**
     * The unit lanes pin time (FixedClock) and drive CONSECUTIVE
     * process() runs to exercise the backoff accumulation and the
     * terminal state — so the double models every PENDING row as due.
     * The due-window filter itself (future next_attempt_at excluded,
     * done/dead never re-selected) is the INTEGRATION lane's subject
     * (CleanupJobsRepositoryTest against the real repository).
     *
     * @return list<AssetCleanupJob>
     */
    public function findDueBatch(int $limit): array
    {
        $due = [];

        foreach ($this->rows as $row) {
            if ($row->status !== \Modules\Asset\Domain\Enums\CleanupJobStatus::PENDING) {
                continue;
            }

            $due[] = $row;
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

    /**
     * S3-M15: the single-worker double — the claim always wins (the
     * concurrency + lease lanes are the INTEGRATION subject against the
     * real repository's atomic CAS).
     */
    public function claim(int $jobId): ?AssetCleanupJob
    {
        $row = $this->rows[$jobId] ?? null;

        if ($row === null || $row->status !== \Modules\Asset\Domain\Enums\CleanupJobStatus::PENDING) {
            return null; // claimed/done/dead rows are never re-claimable
        }

        $claimed = new AssetCleanupJob(
            $row->id,
            $row->jobKind,
            $row->objectKey,
            \Modules\Asset\Domain\Enums\CleanupJobStatus::CLAIMED,
            $row->attempts,
            $row->lastError,
            $row->nextAttemptAt,
            $row->createdAt,
            '2026-12-18 10:00:00',
        );

        $this->rows[$jobId] = $claimed;

        return $claimed;
    }

    /**
     * The reconciliation lane's input (alert-only): the fake ledger owns
     * no version rows — the lanes inject their own READY fixtures through
     * the real repository integration test instead.
     *
     * @return list<int>
     */
    public function findReadyVersionIds(int $limit): array
    {
        return [];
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
