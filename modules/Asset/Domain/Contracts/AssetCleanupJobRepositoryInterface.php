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
     * S3-M15: a CLAIMED row whose LEASE (next_attempt_at) has elapsed is
     * also a candidate — the crashed worker's row recovers through the
     * same selection + the claim CAS.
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

    /**
     * S3-M15 (the work order §8.2's concurrency fix): the ATOMIC lease
     * claim — a single-row CAS UPDATE that moves a pending-due (or
     * lease-expired claimed) row to claimed with the lease window on
     * next_attempt_at. Null = the race was lost (another worker holds
     * the row) — the caller MUST skip it, never process it.
     *
     * The claim never bumps attempts (the retry accounting is untouched).
     */
    public function claim(int $jobId): ?AssetCleanupJob;
}
