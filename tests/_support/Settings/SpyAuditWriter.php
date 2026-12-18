<?php

declare(strict_types=1);

namespace Tests\Support\Settings;

use Common\Contracts\AuditWriterInterface;

/**
 * Settings-module test spy for the cross-module audit contract (ADR-0012):
 * records what SettingsService would hand to the Admin module's audit
 * writer. Lets tests assert every settings change is audited with SAFE
 * old/new values + actor + reason — never secrets (PRD §13.1/§14.1 L6).
 */
final class SpyAuditWriter implements AuditWriterInterface
{
    /** @var list<array{action: string, target_type: string, target_id: int|string|null, context: array<string, mixed>}> */
    public array $records = [];

    public function record(
        string $action,
        string $targetType,
        int|string|null $targetId,
        array $context = [],
    ): void
    {
        $this->records[] = [
            'action'      => $action,
            'target_type' => $targetType,
            'target_id'   => $targetId,
            'context'     => $context,
        ];
    }

    /**
     * @return list<string> action keys in record order
     */
    public function actions(): array
    {
        return array_map(static fn (array $record): string => $record['action'], $this->records);
    }

    /**
     * Records for one settings key, in order.
     *
     * @return list<array<string, mixed>>
     */
    public function recordsFor(string $qualifiedKey): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (array $record): bool => $record['target_id'] === $qualifiedKey,
        ));
    }
}
