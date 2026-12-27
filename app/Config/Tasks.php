<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Tasks\Config\Tasks as BaseTasks;
use CodeIgniter\Tasks\Scheduler;

/**
 * Scheduler configuration (ADR-0004; PRD §12.4).
 *
 * Worker jobs run as spark commands via cron: they are idempotent and
 * safe to re-run (invariant 14). `php spark tasks` is the entrypoint the
 * owner registers in cron/supervisor.
 */
class Tasks extends BaseTasks
{
    public bool $onlyLocal = false; // allowed in all environments; runbook controls frequency

    public function init(Scheduler $scheduler): void
    {
        // Reliable event publication (transactional outbox drain)
        $scheduler->command('outbox:process')->everyMinute();

        // Asset pipeline: queued scans are drained
        $scheduler->command('asset:process-queue')->everyMinute();

        // Asset TTL hygiene (STR-005 / AST-DC-01): expired pre-completion
        // upload sessions are purged WITH their staged bytes.
        $scheduler->command('asset:purge-sessions')->hourly();

        // S3-M03 (AST-S3-05) crash recovery: stale fm-s3-* materializations
        // left by workers killed mid-download are swept hourly.
        $scheduler->command('asset:sweep-temp-files')->hourly();

        // S3-M06 (AST-S3-09): the WOFF2 preview derivative batch
        // (bounded; per-version fail-safe — a preview failure never
        // touches the master).
        $scheduler->command('asset:generate-previews')->hourly();

        // S3-M09 (AST-S3-07): the durable cleanup batch — the retry
        // ledger (bounded exponential backoff, the terminal dead
        // state) + the ready-reference reconciliation (alert-only).
        $scheduler->command('asset:cleanup-orphans')->hourly();

        // S3-M12: the orphan-reconciliation batch — the object-intent
        // ledger (grace + the reference re-check + the durable cleanup
        // scheduling + the closure sweep).
        $scheduler->command('asset:reconcile-object-intents')->hourly();

        // Cart expiry cleanup (CHK-006, idempotent)
        $scheduler->command('cart:cleanup')->daily('03:00');

        // Order payment-window expiry (PAY side of PRD §6.6; idempotent —
        // TransitionGuard rejects already-mutated orders). NEEDS_REVIEW
        // (ADR-0014): if the installed tasks package lacks everyFiveMinutes,
        // use ->cron('*/5 * * * *').
        $scheduler->command('order:expire')->everyFiveMinutes();

        // Checkout session expiry (CHK-004 lifecycle tail; idempotent).
        // NEEDS_REVIEW: everyFifteenMinutes vs ->cron('*/15 * * * *').
        $scheduler->command('checkout:expire-sessions')->everyFifteenMinutes();

        // Delivery grant TTL expiry (STR-008 short-TTL hygiene; idempotent).
        $scheduler->command('delivery:expire-grants')->everyFiveMinutes();

        // Payment reconciliation (PAY-006 SHOULD; idempotent, hourly).
        $scheduler->command('payment:reconcile')->hourly();

        // Retention housekeeping
        $scheduler->command('retention:prune-analytics')->daily('04:00');
    }
}
