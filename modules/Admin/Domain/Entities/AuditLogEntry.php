<?php

declare(strict_types=1);

namespace Modules\Admin\Domain\Entities;

use DateTimeImmutable;
use JsonException;

/**
 * One append-only audit trail row (PRD invariant 13; ADR-0012).
 *
 * Immutable value object: entries are created once by DatabaseAuditWriter
 * (or re-hydrated from storage by the repository) and never mutated —
 * there is intentionally no with*() mutator and no update path.
 *
 * contextJson is ALREADY the scrubbed + length-guarded serialization
 * produced by the writer; the entity never re-scrubs. It may be a
 * truncated (non-decodable) prefix when the original context exceeded
 * AdminRules::MAX_CONTEXT_BYTES — toArray() decodes tolerantly.
 *
 * @covers ADM (audit trail entity)
 */
final class AuditLogEntry
{
    /**
     * @param list<string> $actorGroups actor's groups at action time
     */
    public function __construct(
        public readonly ?int $id,
        public readonly DateTimeImmutable $occurredAt,
        public readonly ?int $actorId,
        public readonly array $actorGroups,
        public readonly string $action,
        public readonly string $targetType,
        public readonly ?string $targetId,
        public readonly ?string $contextJson,
        public readonly ?string $correlationId,
        public readonly DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * Hydrate from an audit_logs row (explicit projection columns only).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $groups = [];

        if (! empty($row['actor_groups'])) {
            try {
                $decoded = json_decode((string) $row['actor_groups'], true, 16, JSON_THROW_ON_ERROR);
                $groups  = is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
            } catch (JsonException) {
                // Malformed groups JSON degrades to "no groups" rather than
                // failing the read; the raw column stays untouched.
                $groups = [];
            }
        }

        return new self(
            isset($row['id']) ? (int) $row['id'] : null,
            new DateTimeImmutable((string) ($row['occurred_at'] ?? 'now')),
            isset($row['actor_id']) ? (int) $row['actor_id'] : null,
            $groups,
            (string) ($row['action'] ?? ''),
            (string) ($row['target_type'] ?? ''),
            isset($row['target_id']) ? (string) $row['target_id'] : null,
            isset($row['context']) && $row['context'] !== null ? (string) $row['context'] : null,
            isset($row['correlation_id']) && $row['correlation_id'] !== null ? (string) $row['correlation_id'] : null,
            new DateTimeImmutable((string) ($row['created_at'] ?? 'now')),
        );
    }

    /**
     * ViewModel-safe payload for the audit viewer. `context` is the decoded
     * array when the stored JSON is intact, the raw (possibly truncated)
     * text when not, null when absent.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'occurred_at'    => $this->occurredAt->format('Y-m-d H:i:s'),
            'actor_id'       => $this->actorId,
            'actor_groups'   => $this->actorGroups,
            'action'         => $this->action,
            'target_type'    => $this->targetType,
            'target_id'      => $this->targetId,
            'context'        => self::decodeContext($this->contextJson),
            'correlation_id' => $this->correlationId,
            'created_at'     => $this->createdAt->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @return array<string, mixed>|string|null
     */
    private static function decodeContext(?string $json): array|string|null
    {
        if ($json === null || $json === '') {
            return null;
        }

        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : $json;
        } catch (JsonException) {
            // Truncated prefix (MAX_CONTEXT_BYTES) or legacy text — show the
            // raw stored text instead of failing the viewer.
            return $json;
        }
    }
}
