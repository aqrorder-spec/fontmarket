<?php

declare(strict_types=1);

namespace Modules\Analytics\Domain\Entities;

use DateTimeImmutable;

/**
 * One appended analytics fact (PRD §6.12 ANA; ANA-003).
 *
 * The entity mirrors one analytics_events row. payload is the PII-free
 * scrubbed JSON context (keys matching /email|password|token|secret|url/i
 * were stripped by the recorder BEFORE persisting — redaction discipline
 * is a write-side invariant; rows never contain credentials or contact
 * data). correlation_id is Common\Log\CorrelationId::current() captured
 * at record time: the kernel DomainEvent base carries no correlation
 * field, and actors live in payloads where present (buyer_id/user_id/
 * creator_id/actor_id) — the extracted actor_id is the only person
 * reference in the row, an opaque id.
 */
final class AnalyticsEvent
{
    /**
     * @param array<string, mixed> $payload scrubbed, JSON-ready context
     * @param string|null          $eventId PM4-ANA-01: the outbox row's event id for a
     *                                    REDELIVERED domain fact (the idempotency
     *                                    anchor); null for the direct-recorded names
     */
    public function __construct(
        public readonly ?int $id,
        public readonly string $eventName,
        public readonly ?string $sourceModule,
        public readonly DateTimeImmutable $occurredAt,
        public readonly ?int $actorId,
        public readonly ?string $correlationId,
        public readonly array $payload,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?string $eventId = null,
    ) {
    }

    /**
     * Rehydrate from a repository row (payload column is JSON text).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $payload = $row['payload'] ?? null;
        $decoded = is_string($payload) ? json_decode($payload, true) : $payload;

        return new self(
            isset($row['id']) && $row['id'] !== null ? (int) $row['id'] : null,
            (string) ($row['event_name'] ?? ''),
            isset($row['source_module']) && $row['source_module'] !== null ? (string) $row['source_module'] : null,
            self::asDateTime($row['occurred_at'] ?? 'now'),
            isset($row['actor_id']) && $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
            isset($row['correlation_id']) && $row['correlation_id'] !== null ? (string) $row['correlation_id'] : null,
            is_array($decoded) ? $decoded : [],
            self::asDateTime($row['created_at'] ?? 'now'),
            isset($row['event_id']) && $row['event_id'] !== null ? (string) $row['event_id'] : null,
        );
    }

    /**
     * Insert-shaped row (columns exactly; id excluded when unassigned).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $json = json_encode($this->payload, JSON_UNESCAPED_UNICODE);

        return [
            'event_name'     => $this->eventName,
            'source_module'  => $this->sourceModule,
            'occurred_at'    => $this->occurredAt->format('Y-m-d H:i:s'),
            'actor_id'       => $this->actorId,
            'correlation_id' => $this->correlationId,
            'payload'        => $json === false ? '{}' : $json,
            'created_at'     => $this->createdAt->format('Y-m-d H:i:s'),
            'event_id'       => $this->eventId,
        ];
    }

    private static function asDateTime(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        $text = (string) $value;

        return new DateTimeImmutable($text === '' ? 'now' : $text);
    }
}
