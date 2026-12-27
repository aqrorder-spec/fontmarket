<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

use Modules\Asset\Domain\Enums\CleanupJobStatus;

/**
 * A durable cleanup job row (S3-M09 / AST-S3-07): the retry ledger for
 * object deletes that failed best-effort. ONE row per (job_kind,
 * object_key) — the unique key; enqueue is idempotent and every state
 * transition reuses the SAME row (attempts/backoff/terminal state).
 *
 * The row deliberately carries NO foreign keys: cleanup evidence must
 * outlive the rows it references (deleting a version must never
 * cascade-delete the pending cleanup work for its bytes).
 *
 * @covers S3-M09
 */
final class AssetCleanupJob
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $jobKind,
        public readonly string $objectKey,
        public readonly CleanupJobStatus $status,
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
            (string) $row['job_kind'],
            (string) $row['object_key'],
            CleanupJobStatus::from((string) $row['status']),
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
            'job_kind'       => $this->jobKind,
            'object_key'     => $this->objectKey,
            'status'         => $this->status->value,
            'attempts'       => $this->attempts,
            'last_error'     => $this->lastError,
            'next_attempt_at' => $this->nextAttemptAt,
            'created_at'     => $this->createdAt,
            'updated_at'    => $this->updatedAt,
        ];
    }

    /** The successful retry: the row closes as done. */
    public function asDone(string $now): self
    {
        return new self($this->id, $this->jobKind, $this->objectKey, CleanupJobStatus::DONE, $this->attempts, $this->lastError, null, $this->createdAt, $now);
    }

    /** The failed retry: bounded exponential backoff, still pending. */
    public function asRetry(int $attempts, string $error, string $nextAttemptAt, string $now): self
    {
        return new self($this->id, $this->jobKind, $this->objectKey, CleanupJobStatus::PENDING, $attempts, $error, $nextAttemptAt, $this->createdAt, $now);
    }

    /** The terminal dead-letter state (operator visibility). */
    public function asDead(int $attempts, string $error, string $now): self
    {
        return new self($this->id, $this->jobKind, $this->objectKey, CleanupJobStatus::DEAD, $attempts, $error, null, $this->createdAt, $now);
    }

    /**
     * S3-M12: the referenced-skip closure — the processor's pre-delete
     * reference re-check found the object has BECOME referenced (the
     * reconciler -> processor race window): the delete is REFUSED, the
     * row closes as done with the operator-visible skip note (never a
     * destructive delete of referenced material).
     */
    public function asSkippedReferenced(string $now): self
    {
        return new self($this->id, $this->jobKind, $this->objectKey, CleanupJobStatus::DONE, $this->attempts, 'skipped: the object became referenced — the delete is refused', null, $this->createdAt, $now);
    }

    /**
     * The ledger's redaction posture (plan invariant 4 / AST-DC-07):
     * last_error carries STORAGE FAILURE MESSAGES only — every
     * URL-shaped token (query strings, signatures, presigned values)
     * collapses to '[redacted]' BEFORE truncation, so no secret can
     * ride the evidence row through either the enqueue or the retry
     * path.
     */
    public static function redactError(string $raw, int $maxLength = 240): string
    {
        $redacted = (string) preg_replace('#(?:https?|ftps?)://\S+#i', '[redacted]', $raw);

        return mb_substr($redacted, 0, $maxLength);
    }
}
