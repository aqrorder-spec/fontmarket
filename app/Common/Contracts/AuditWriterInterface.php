<?php

declare(strict_types=1);

namespace Common\Contracts;

/**
 * Cross-module audit contract (ADR-0012; PRD §8.3, invariant 13).
 *
 * The Admin module owns the `audit_logs` table and implements this
 * interface; every other module writes audit rows ONLY through it.
 * The kernel binding (app/Config/Services::auditWriter()) resolves the
 * REAL Admin-module writer (Modules\Admin\...\DatabaseAuditWriter) with
 * the NullAuditWriter fallback applying only when the module tree is
 * absent (docblock corrected by PM-RIDER-01 §1.6e — the old "is bound
 * until the Admin module lands" wording described a pre-landing state).
 */
interface AuditWriterInterface
{
    /**
     * Record a sensitive-action audit event. Safe to call inside an open
     * database transaction. Context must NOT contain secrets, tokens,
     * presigned URLs, or PII beyond what policy allows (PRD §14.1 L6).
     *
     * @param array<string, mixed> $context
     */
    public function record(
        string $action,
        string $targetType,
        int|string|null $targetId,
        array $context = [],
    ): void;
}
