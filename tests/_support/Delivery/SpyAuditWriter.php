<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Common\Contracts\AuditWriterInterface;

/**
 * Audit writer spy (unit lane): records audit calls in order, including
 * the context arrays (asserting URL/object-key redaction, PRD §6.12).
 */
final class SpyAuditWriter implements AuditWriterInterface
{
    /** @var list<array<string, mixed>> */
    public array $entries = [];

    public function record(
        string $action,
        string $targetType,
        int|string|null $targetId,
        array $context = [],
    ): void {
        $this->entries[] = [
            'action'     => $action,
            'targetType' => $targetType,
            'targetId'   => $targetId,
            'context'    => $context,
        ];
    }

    /**
     * @return list<string>
     */
    public function actions(): array
    {
        return array_map(static fn (array $entry): string => (string) $entry['action'], $this->entries);
    }

    /**
     * Serialized context of every entry — leak assertions search this
     * (e.g. presigned URLs must never appear).
     */
    public function serializedContext(): string
    {
        return json_encode(
            array_map(static fn (array $entry): array => $entry['context'], $this->entries),
            JSON_THROW_ON_ERROR,
        );
    }
}
