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

        // Cart expiry cleanup (CHK-006, idempotent)
        $scheduler->command('cart:cleanup')->daily('03:00');

        // Retention housekeeping
        $scheduler->command('retention:prune-analytics')->daily('04:00');
    }
}
