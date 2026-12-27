<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\Entities\ObjectIntent;

/**
 * Object-intent persistence seam (S3-M12 — the orphan-crash-window
 * ledger).
 *
 * The ledger is evidence: ONE row per (intent_kind, object_key) — the
 * unique key; record() is the idempotent entry written BEFORE the
 * object-storage operation that can orphan. The reconciler selects the
 * bounded batches (the pending rows past the grace horizon; the
 * cleanup_pending rows for the closure sweep) and persists the state
 * transitions. markReferenced/markDone are the quiet call-site
 * conveniences (an absent row is a no-op, never an error).
 *
 * The ACTIVE retry machinery stays the M09 cleanup ledger's — this
 * ledger only records the INTENT and closes it.
 *
 * @covers S3-M12
 */
interface ObjectIntentRepositoryInterface
{
    /**
     * The durable entry point: an existing (kind, key) row is returned
     * as-is (never duplicated).
     */
    public function record(string $intentKind, string $objectKey, ?int $expectedVersionId): ObjectIntent;

    /** The row for (kind, key), when it exists. */
    public function findFor(string $intentKind, string $objectKey): ?ObjectIntent;

    /**
     * The PENDING intents recorded strictly before the horizon string
     * (the orphan candidates), oldest-first, bounded.
     *
     * @return list<ObjectIntent>
     */
    public function findPendingBeyond(string $createdBefore, int $limit): array;

    /**
     * The CLEANUP_PENDING intents (the closure sweep's input),
     * oldest-first, bounded.
     *
     * @return list<ObjectIntent>
     */
    public function findCleanupPending(int $limit): array;

    /** Persist a state transition on the EXISTING row (stamps updated_at). */
    public function save(ObjectIntent $intent): ObjectIntent;

    /** Quiet marker: the reference exists now (a pending row moves to referenced; absent rows are no-ops). */
    public function markReferenced(string $intentKind, string $objectKey): void;

    /** Quiet marker: the operation closed with no cleanup material (absent rows are no-ops). */
    public function markDone(string $intentKind, string $objectKey): void;
}
