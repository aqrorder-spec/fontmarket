<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Entities;

use Modules\Notification\Domain\Enums\OutboxStatus;

/**
 * Outbox row snapshot (transactional outbox, ADR-0011; PRD §8.3 invariant 15).
 *
 * Immutable row entity: fromRow/toArray round-trip the persisted shape (the
 * payload column is a JSON document on the row, a decoded array in memory);
 * withStatus builds the next state for repository writes. DATETIME columns
 * stay 'Y-m-d H:i:s' strings for row fidelity.
 */
final class OutboxEvent
{
    /**
     * @param array<string, mixed> $payload decoded event payload (ids +
     *      amounts only — no PII/secrets, kernel contract PRD §6.12)
     */
    public function __construct(
        public readonly ?int $id,
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly string $aggregateId,
        public readonly string $occurredAt,
        public readonly ?string $sourceModule,
        public readonly int $schemaVersion,
        public readonly array $payload,
        public readonly OutboxStatus $status = OutboxStatus::Pending,
        public readonly int $attempts = 0,
        public readonly ?string $nextAttemptAt = null,
        public readonly ?string $lastError = null,
        public readonly ?string $createdAt = null,
        public readonly ?string $updatedAt = null,
    ) {
    }

    /**
     * @param array<string, mixed|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            eventId: (string) ($row['event_id'] ?? ''),
            eventName: (string) ($row['event_name'] ?? ''),
            aggregateId: (string) ($row['aggregate_id'] ?? ''),
            occurredAt: (string) ($row['occurred_at'] ?? ''),
            sourceModule: self::nullableString($row['source_module'] ?? null),
            schemaVersion: (int) ($row['schema_version'] ?? 1),
            payload: self::decodePayload((string) ($row['payload'] ?? '')),
            status: self::statusOf((string) ($row['status'] ?? OutboxStatus::Pending->value)),
            attempts: (int) ($row['attempts'] ?? 0),
            nextAttemptAt: self::nullableString($row['next_attempt_at'] ?? null),
            lastError: self::nullableString($row['last_error'] ?? null),
            createdAt: self::nullableString($row['created_at'] ?? null),
            updatedAt: self::nullableString($row['updated_at'] ?? null),
        );
    }

    /**
     * Persisted-row shape (payload re-encoded to its JSON column form).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'event_id'        => $this->eventId,
            'event_name'      => $this->eventName,
            'aggregate_id'    => $this->aggregateId,
            'occurred_at'     => $this->occurredAt,
            'source_module'   => $this->sourceModule,
            'schema_version'  => $this->schemaVersion,
            'payload'         => self::encodePayload($this->payload),
            'status'          => $this->status->value,
            'attempts'        => $this->attempts,
            'next_attempt_at' => $this->nextAttemptAt,
            'last_error'      => $this->lastError,
            'created_at'      => $this->createdAt,
            'updated_at'      => $this->updatedAt,
        ];
    }

    /** Clone-with for the processor's transitions (legal set in OutboxStatus). */
    public function withStatus(OutboxStatus $status): self
    {
        return new self(
            $this->id,
            $this->eventId,
            $this->eventName,
            $this->aggregateId,
            $this->occurredAt,
            $this->sourceModule,
            $this->schemaVersion,
            $this->payload,
            $status,
            $this->attempts,
            $this->nextAttemptAt,
            $this->lastError,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function encodePayload(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? '[]' : $json;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodePayload(string $json): array
    {
        if ($json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function statusOf(string $value): OutboxStatus
    {
        try {
            return OutboxStatus::from($value);
        } catch (\ValueError) {
            // Defensive row decoding: unknown legacy status degrades to the
            // safe drainable default instead of fataling the whole batch.
            return OutboxStatus::Pending;
        }
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
