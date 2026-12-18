<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Common\Contracts\AuditWriterInterface;

/**
 * Feature-test audit spy (Finance module lanes): records what the module
 * hands to the Admin module's audit writer (ADR-0012). Lets tests assert
 * privileged finance actions are audited WITHOUT secrets — mirrors the
 * Order spy.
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
    ): void {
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
}
