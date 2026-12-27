<?php

declare(strict_types=1);

namespace Modules\Asset\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Asset\Config\Services as AssetServices;

/**
 * S3-M09 (AST-S3-07): the durable cleanup batch — process the due
 * retry ledger (bounded exponential backoff, the terminal dead state)
 * + reconcile the ready references (alert-only). Scheduled HOURLY via
 * app/Config/Tasks.php (the purge-sessions precedent).
 *
 * @covers S3-M09
 */
final class AssetCleanupOrphansCommand extends BaseCommand
{
    protected $group       = 'asset';
    protected $name        = 'asset:cleanup-orphans';
    protected $description = 'Processes the durable cleanup retry ledger (backoff, terminal dead state) and reconciles ready-object references (alert-only).';

    protected $usage = 'spark asset:cleanup-orphans';

    private const BATCH_LIMIT = 25;

    public function run(array $params): void
    {
        $cleanup    = AssetServices::processCleanupJobs()->process(self::BATCH_LIMIT);
        $reconciled = AssetServices::reconcileReadyReferences()->reconcile(self::BATCH_LIMIT);

        $ledger = AssetServices::assetCleanupJobRepository()->countByStatus();

        CLI::write(sprintf(
            'Cleanup ledger: %d due — done %d, retried %d (backoff), dead %d; reconciliation: %d ready checked, %d MISSING (alerted); ledger now: pending %d, done %d, dead %d.',
            $cleanup['processed'],
            $cleanup['done'],
            $cleanup['failed'],
            $cleanup['dead'],
            $reconciled['checked'],
            $reconciled['missing'],
            $ledger['pending'] ?? 0,
            $ledger['done'] ?? 0,
            $ledger['dead'] ?? 0,
        ), ($reconciled['missing'] > 0 || $cleanup['dead'] > 0) ? 'red' : 'yellow');
    }
}
