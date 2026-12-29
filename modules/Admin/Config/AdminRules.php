<?php

declare(strict_types=1);

namespace Modules\Admin\Config;

/**
 * Admin module policy constants (ADM; PRD §14.1 L6 privacy scrub rules).
 *
 * CONTEXT_SCRUB_PATTERN — audit context KEY names that are ALWAYS stripped
 * before anything is persisted. Matching is case-insensitive substring
 * (regex over the key name) so nested variants like 'auth_token' or
 * 'password_hint' are caught too.
 */
final class AdminRules
{
    /**
     * Sensitive context KEY names stripped by DatabaseAuditWriter.
     * Matches: pass(word), secret, token, signature, url, authorization,
     * cookie — anywhere in the key, any case.
     */
    public const CONTEXT_SCRUB_PATTERN = '/pass|secret|token|signature|url|authorization|cookie/i';

    /**
     * Hard byte budget for one serialized audit context. Oversized
     * serializations are re-encoded as the DECODABLE envelope
     * {"_truncated": true, "preview": …} with the preview shrinking
     * until the whole envelope fits this budget — mb-safe, never a
     * split multibyte character (MySQL strict mode rejects those).
     */
    public const MAX_CONTEXT_BYTES = 4096;

    /**
     * Retention policy marker: audit_logs rows are never updated or
     * deleted (PRD invariant 13 — append-only trail).
     */
    public const RETENTION_NONE = 'append-only';

    /**
     * Rolling window (days) for the dashboard audit summary tile
     * (AuditLogQuery::actionSummary) — mirrors the Analytics window.
     */
    public const ACTION_SUMMARY_WINDOW_DAYS = 30;

    /**
     * Dashboards read cross-module aggregates over this rolling window.
     */
    public const DASHBOARD_WINDOW_DAYS = 30;
}
