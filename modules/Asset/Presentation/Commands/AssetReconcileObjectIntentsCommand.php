<?php

declare(strict_types=1);

namespace Modules\Asset\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Asset\Config\Services as AssetServices;

/**
 * S3-M12: the orphan-reconciliation batch — the pending object intents
 * past the grace horizon get the reference re-check, the unreferenced
 * ones are scheduled through the M09 durable cleanup ledger, and the
 * closure sweep closes the scheduled intents whose cleanup jobs ended.
 * Scheduled HOURLY via app/Config/Tasks.php (the cleanup-orphans
 * precedent).
 *
 * @covers S3-M12
 */
final class AssetReconcileObjectIntentsCommand extends BaseCommand
{
    protected $group       = 'asset';
    protected $name        = 'asset:reconcile-object-intents';
    protected $description = 'Reconciles the durable object-intent ledger (grace + reference re-check + the M09 cleanup scheduling + the closure sweep).';

    protected $usage = 'spark asset:reconcile-object-intents';

    private const BATCH_LIMIT = 25;

    public function run(array $params): void
    {
        $summary = AssetServices::reconcileObjectIntents()->reconcile(self::BATCH_LIMIT);

        CLI::write(sprintf(
            'Object intents: %d checked past grace — %d referenced (delete cancelled), %d scheduled (durable cleanup), %d swept closed.',
            $summary['checked'],
            $summary['referenced'],
            $summary['scheduled'],
            $summary['swept'],
        ), 'yellow');
    }
}
