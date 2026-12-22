<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Common\Contracts\AuditWriterInterface;

/**
 * Audit spy for the Payment module test lanes: records what the module
 * hands to the Admin module's audit writer (ADR-0012). Lets tests
 * assert privileged payment actions are audited WITHOUT secrets —
 * mirrors the Order/Catalog spies.
 */
final class SpyAuditWriter implements AuditWriterInterface
{
    /** @var list<array{action: string, target_type: string, target_id: int|string|null, context: array<string, mixed>}> */
    public array $records = [];

    /** Session-19 failure-injection seam: throw on record (F-09 lane). */
    public bool $failOnRecord = false;

    public function record(
        string $action,
        string $targetType,
        int|string|null $targetId,
        array $context = [],
    ): void {
        if ($this->failOnRecord) {
            throw new \RuntimeException('scripted audit writer failure');
        }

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
     * @return list<int|string|null> target ids recorded for one action
     */
    public function targetIdsFor(string $action): array
    {
        $ids = [];

        foreach ($this->records as $record) {
            if ($record['action'] === $action) {
                $ids[] = $record['target_id'];
            }
        }

        return $ids;
    }
}
