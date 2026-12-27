<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

use Modules\Asset\Domain\Enums\ObjectIntentState;

/**
 * A durable object-intent row (S3-M12): the orphan-crash-window ledger.
 *
 * ONE row per (intent_kind, object_key) — the unique key; record() is the
 * idempotent entry written BEFORE the object-storage operation that can
 * orphan (the sealed promotion copy target, the preview derivative
 * target). The reconciler drives the state machine; the ACTIVE retry
 * machinery stays the M09 cleanup ledger's (attempts/next_attempt_at
 * here are the work-order minimum schema's reserved fields).
 *
 * The row deliberately carries NO foreign keys — including on
 * expected_version_id: intent evidence must OUTLIVE the rows it
 * references (a version row deleted while its orphan intent is still
 * pending must never cascade-delete the pending reconciliation work;
 * the M09 ledger posture, verbatim).
 *
 * @covers S3-M12
 */
final class ObjectIntent
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $intentKind,
        public readonly string $objectKey,
        public readonly ?int $expectedVersionId,
        public readonly ObjectIntentState $state,
        public readonly int $attempts,
        public readonly ?string $lastError,
        public readonly ?string $nextAttemptAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
    }

    /** Repository hydration seam. */
    public static function fromRow(array $row): self
    {
        return new self(
            isset($row['id']) ? (int) $row['id'] : null,
            (string) $row['intent_kind'],
            (string) $row['object_key'],
            isset($row['expected_version_id']) && $row['expected_version_id'] !== null ? (int) $row['expected_version_id'] : null,
            ObjectIntentState::from((string) $row['state']),
            (int) ($row['attempts'] ?? 0),
            $row['last_error'] ?? null,
            $row['next_attempt_at'] ?? null,
            $row['created_at'] ?? null,
            $row['updated_at'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    public function toRow(): array
    {
        return [
            'intent_kind'        => $this->intentKind,
            'object_key'         => $this->objectKey,
            'expected_version_id' => $this->expectedVersionId,
            'state'              => $this->state->value,
            'attempts'           => $this->attempts,
            'last_error'         => $this->lastError,
            'next_attempt_at'   => $this->nextAttemptAt,
            'created_at'         => $this->createdAt,
            'updated_at'         => $this->updatedAt,
        ];
    }

    /** The reference exists — never cleanup material. */
    public function asReferenced(string $now): self
    {
        return new self($this->id, $this->intentKind, $this->objectKey, $this->expectedVersionId, ObjectIntentState::REFERENCED, $this->attempts, $this->lastError, null, $this->createdAt, $now);
    }

    /** Unreferenced past grace — the durable cleanup is scheduled. */
    public function asCleanupPending(string $now): self
    {
        return new self($this->id, $this->intentKind, $this->objectKey, $this->expectedVersionId, ObjectIntentState::CLEANUP_PENDING, $this->attempts, $this->lastError, $this->nextAttemptAt, $this->createdAt, $now);
    }

    /** The scheduled cleanup closed (or the operation never landed). */
    public function asDone(string $now): self
    {
        return new self($this->id, $this->intentKind, $this->objectKey, $this->expectedVersionId, ObjectIntentState::DONE, $this->attempts, $this->lastError, null, $this->createdAt, $now);
    }

    /** The scheduled cleanup terminated dead — the operator lane. */
    public function asDead(string $now): self
    {
        return new self($this->id, $this->intentKind, $this->objectKey, $this->expectedVersionId, ObjectIntentState::DEAD, $this->attempts, $this->lastError, null, $this->createdAt, $now);
    }
}
