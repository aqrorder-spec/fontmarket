<?php

declare(strict_types=1);

namespace Common\Audit;

use Common\Contracts\AuditWriterInterface;

/**
 * Fallback audit binding until the Admin module lands (ADR-0012).
 * No-op after logging — callers need no null checks.
 */
final class NullAuditWriter implements AuditWriterInterface
{
    public function record(
        string $action,
        string $targetType,
        int|string|null $targetId,
        array $context = [],
    ): void
    {
        log_message(
            'info',
            '[audit.null] record dropped (Admin module not installed): {action} target={targetType}#{targetId}',
            ['action' => $action, 'targetType' => $targetType, 'targetId' => (string) $targetId],
        );
    }
}
