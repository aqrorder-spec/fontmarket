<?php

declare(strict_types=1);

namespace Tests\Support\License;

use Common\Contracts\AuditWriterInterface;

/**
 * Audit spy (License module lanes): records sensitive-action audit rows
 * (license.entitlement_issued / license.entitlement_status_changed) so
 * LIC-003/005 recording acceptance is assertable without the Admin
 * module's audit_logs table.
 */
final class SpyAuditWriter implements AuditWriterInterface
{
    /** @var list<array{action: string, targetType: string, targetId: int|string|null, context: array<string, mixed>}> */
    public array $records = [];

    public function record(
        string $action,
        string $targetType,
        int|string|null $targetId,
        array $context = [],
    ): void {
        $this->records[] = [
            'action'     => $action,
            'targetType' => $targetType,
            'targetId'   => $targetId,
            'context'    => $context,
        ];
    }

    /** @return list<int|string|null> target ids recorded for the action */
    public function targetIdsFor(string $action): array
    {
        $ids = [];

        foreach ($this->records as $record) {
            if ($record['action'] === $action) {
                $ids[] = $record['targetId'];
            }
        }

        return $ids;
    }
}
