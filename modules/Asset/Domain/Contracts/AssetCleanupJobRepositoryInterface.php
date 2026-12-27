<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\Entities\AssetCleanupJob;

/**
 * Cleanup job persistence seam (S3-M09 / AST-S3-07).
 *
 * The ledger is evidence: ONE row per (job_kind, object_key) — the
 * unique key; enqueueIfAbsent is the idempotent entry, save() persists
 * the state transitions (done/retry/dead), findDueBatch selects the
 * pending rows whose backoff window has elapsed.
 *
 * @covers S3-M09
 */
interface AssetCleanupJobRepositoryInterface
{
    /** The durable entry point: an existing row is returned as-is (never duplicated). */
    public function enqueueIfAbsent(string $jobKind, string $objectKey, string $reason): AssetCleanupJob;

    /**
     * The pending rows whose next_attempt_at has elapsed, oldest-first.
     *
     * @return list<AssetCleanupJob>
     */
    public function findDueBatch(int $limit): array;

    /** Persist a state transition on the EXISTING row (stamps updated_at). */
    public function save(AssetCleanupJob $job): AssetCleanupJob;

    /** The row for (kind, key), when it exists. */
    public function findFor(string $jobKind, string $objectKey): ?AssetCleanupJob;

    /**
     * READY asset_version ids (bounded, oldest-first) — the
     * reconciliation lane's input (alert-only, never deletes).
     *
     * @return list<int>
     */
    public function findReadyVersionIds(int $limit): array;

    /** @return array<string, int> status => count (the operator summary) */
    public function countByStatus(): array;
}
