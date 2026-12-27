<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\ObjectIntentRepositoryInterface;
use Modules\Asset\Domain\Entities\ObjectIntent;
use Modules\Asset\Domain\Enums\ObjectIntentState;

/**
 * In-memory object-intent ledger double (S3-M12 lanes).
 *
 * The double mirrors the real repository's semantics: the idempotent
 * record() (the (intent_kind, object_key) unique key), the bounded
 * horizon/cleanup-pending selections, and the quiet state-marker
 * conveniences. `now` is backdatable so a lane can simulate the crash
 * (the intent recorded in the past, the grace horizon elapsed);
 * `failFindPending` simulates the ledger-scan failure (the inventory
 * fail-closed lane).
 *
 * @covers S3-M12
 */
final class FakeObjectIntentRepository implements ObjectIntentRepositoryInterface
{
    /** @var array<int, ObjectIntent> */
    public array $rows = [];

    public string $now = '2026-12-18 10:00:00';

    public bool $failFindPending = false;

    private int $nextId = 1;

    public function record(string $intentKind, string $objectKey, ?int $expectedVersionId): ObjectIntent
    {
        $existing = $this->findFor($intentKind, $objectKey);

        if ($existing !== null) {
            return $existing;
        }

        $intent = new ObjectIntent(
            $this->nextId++,
            $intentKind,
            $objectKey,
            $expectedVersionId,
            ObjectIntentState::PENDING,
            0,
            null,
            null,
            $this->now,
            $this->now,
        );
        $this->rows[(int) $intent->id] = $intent;

        return $intent;
    }

    public function findFor(string $intentKind, string $objectKey): ?ObjectIntent
    {
        foreach ($this->rows as $row) {
            if ($row->intentKind === $intentKind && $row->objectKey === $objectKey) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The pending intents recorded strictly before the horizon string,
     * oldest-first, bounded.
     *
     * @return list<ObjectIntent>
     */
    public function findPendingBeyond(string $createdBefore, int $limit): array
    {
        if ($this->failFindPending) {
            throw new \RuntimeException('The object-intent ledger scan failed (the inventory-failure lane).');
        }

        $pending = [];

        foreach ($this->rows as $row) {
            if ($row->state !== ObjectIntentState::PENDING) {
                continue;
            }

            if ((string) $row->createdAt < $createdBefore) {
                $pending[] = $row;
            }
        }

        return array_slice($pending, 0, max(1, $limit));
    }

    /**
     * @return list<ObjectIntent>
     */
    public function findCleanupPending(int $limit): array
    {
        $sweep = [];

        foreach ($this->rows as $row) {
            if ($row->state === ObjectIntentState::CLEANUP_PENDING) {
                $sweep[] = $row;
            }
        }

        return array_slice($sweep, 0, max(1, $limit));
    }

    public function save(ObjectIntent $intent): ObjectIntent
    {
        $this->rows[(int) $intent->id] = $intent;

        return $intent;
    }

    public function markReferenced(string $intentKind, string $objectKey): void
    {
        $row = $this->findFor($intentKind, $objectKey);

        if ($row === null || $row->state !== ObjectIntentState::PENDING) {
            return; // quiet: an absent/already-moved row is never an error
        }

        $this->save($row->asReferenced($this->now));
    }

    public function markDone(string $intentKind, string $objectKey): void
    {
        $row = $this->findFor($intentKind, $objectKey);

        if ($row === null) {
            return;
        }

        $this->save($row->asDone($this->now));
    }

    /** @return list<ObjectIntent> */
    public function all(): array
    {
        return array_values($this->rows);
    }
}
