<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Entities;

use Modules\Notification\Domain\Enums\AttemptStatus;

/**
 * One email delivery attempt against one outbox row (PRD §6.13).
 *
 * Immutable log record; the repository only ever inserts. 'recipient' stores
 * the operational delivery address — that is deliberate (delivery
 * bookkeeping) but it is PII: nothing beyond this table (analytics, logs,
 * event payloads) may persist it.
 */
final class NotificationAttempt
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $outboxEventId,
        public readonly string $recipient,
        public readonly AttemptStatus $status,
        public readonly ?string $templateKey = null,
        public readonly string $channel = 'email',
        public readonly ?string $providerStatus = null,
        public readonly ?string $error = null,
        public readonly ?string $createdAt = null,
    ) {
    }

    /**
     * @param array<string, mixed|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            outboxEventId: (int) ($row['outbox_event_id'] ?? 0),
            recipient: (string) ($row['recipient'] ?? ''),
            status: self::statusOf((string) ($row['status'] ?? AttemptStatus::Failed->value)),
            templateKey: isset($row['template_key']) && $row['template_key'] !== null ? (string) $row['template_key'] : null,
            channel: (string) ($row['channel'] ?? 'email'),
            providerStatus: isset($row['provider_status']) && $row['provider_status'] !== null ? (string) $row['provider_status'] : null,
            error: isset($row['error']) && $row['error'] !== null ? (string) $row['error'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'outbox_event_id' => $this->outboxEventId,
            'template_key'    => $this->templateKey,
            'channel'         => $this->channel,
            'recipient'       => $this->recipient,
            'status'          => $this->status->value,
            'provider_status' => $this->providerStatus,
            'error'           => $this->error,
            'created_at'      => $this->createdAt,
        ];
    }

    /** Status clone-with (kept for API symmetry with the other entities). */
    public function withStatus(AttemptStatus $status): self
    {
        return new self(
            $this->id,
            $this->outboxEventId,
            $this->recipient,
            $status,
            $this->templateKey,
            $this->channel,
            $this->providerStatus,
            $this->error,
            $this->createdAt,
        );
    }

    private static function statusOf(string $value): AttemptStatus
    {
        try {
            return AttemptStatus::from($value);
        } catch (\ValueError) {
            // Defensive row decoding: unknown value degrades to 'failed' so
            // operators inspecting the log see the anomaly instead of a crash.
            return AttemptStatus::Failed;
        }
    }
}
