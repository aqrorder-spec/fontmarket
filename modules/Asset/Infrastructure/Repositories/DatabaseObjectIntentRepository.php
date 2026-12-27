<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\ObjectIntentRepositoryInterface;
use Modules\Asset\Domain\Entities\ObjectIntent;
use Modules\Asset\Domain\Enums\ObjectIntentState;
use Modules\Asset\Infrastructure\Models\AssetObjectIntentsModel;

/**
 * CI4 query-builder repository for asset_object_intents (S3-M12 — the
 * orphan-crash-window ledger). record() is conditional-insert semantics
 * (the unique (intent_kind, object_key) key); findPendingBeyond selects
 * the pending rows recorded before the grace horizon (oldest-first,
 * bounded); findCleanupPending selects the closure-sweep input.
 *
 * @covers S3-M12
 */
final class DatabaseObjectIntentRepository implements ObjectIntentRepositoryInterface
{
    private const PROJECTION = 'id, intent_kind, object_key, expected_version_id, state, attempts, last_error, next_attempt_at, created_at, updated_at';

    public function __construct(
        private readonly AssetObjectIntentsModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function record(string $intentKind, string $objectKey, ?int $expectedVersionId): ObjectIntent
    {
        $existing = $this->findFor($intentKind, $objectKey);

        if ($existing !== null) {
            return $existing;
        }

        try {
            $this->model->insert([
                'intent_kind'        => $intentKind,
                'object_key'         => $objectKey,
                'expected_version_id' => $expectedVersionId,
                'state'              => ObjectIntentState::PENDING->value,
                'attempts'           => 0,
                'last_error'         => null,
                'next_attempt_at'    => null,
                'created_at'         => $this->clock->nowString(),
                'updated_at'         => $this->clock->nowString(),
            ], true);
        } catch (\Throwable $insertFailure) {
            // The unique raced us: another worker recorded the same
            // (kind, key) — idempotent by contract, return the winner.
            // The re-read failure (when it happens) carries the SWALLOWED
            // insert failure's message — never a silent ledger hole.
            return $this->findFor($intentKind, $objectKey)
                ?? throw new \RuntimeException(
                    'Recorded object intent could not be re-read after the insert failure: ' . $insertFailure->getMessage(),
                    0,
                    $insertFailure,
                );
        }

        return $this->findFor($intentKind, $objectKey)
            ?? throw new \RuntimeException('Recorded object intent could not be re-read.');
    }

    public function findFor(string $intentKind, string $objectKey): ?ObjectIntent
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('intent_kind', $intentKind)
            ->where('object_key', $objectKey)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : ObjectIntent::fromRow($row);
    }

    public function findPendingBeyond(string $createdBefore, int $limit): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('state', ObjectIntentState::PENDING->value)
            ->where('created_at <', $createdBefore)
            ->orderBy('id', 'ASC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): ObjectIntent => ObjectIntent::fromRow($row), $rows);
    }

    public function findCleanupPending(int $limit): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('state', ObjectIntentState::CLEANUP_PENDING->value)
            ->orderBy('id', 'ASC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): ObjectIntent => ObjectIntent::fromRow($row), $rows);
    }

    public function save(ObjectIntent $intent): ObjectIntent
    {
        if ($intent->id === null) {
            throw new \RuntimeException('An object-intent update requires a persisted row id.');
        }

        $this->model->builder()
            ->where('id', $intent->id)
            ->update($intent->toRow() + ['updated_at' => $this->clock->nowString()]);

        return $this->findFor($intent->intentKind, $intent->objectKey)
            ?? throw new \RuntimeException('Updated object intent could not be re-read.');
    }

    public function markReferenced(string $intentKind, string $objectKey): void
    {
        $row = $this->findFor($intentKind, $objectKey);

        if ($row === null || $row->state !== ObjectIntentState::PENDING) {
            return; // quiet: absent/already-moved rows are never an error
        }

        $this->save($row->asReferenced($this->clock->nowString()));
    }

    public function markDone(string $intentKind, string $objectKey): void
    {
        $row = $this->findFor($intentKind, $objectKey);

        if ($row === null) {
            return;
        }

        $this->save($row->asDone($this->clock->nowString()));
    }
}
