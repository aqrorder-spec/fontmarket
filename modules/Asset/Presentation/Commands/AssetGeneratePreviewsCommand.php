<?php

declare(strict_types=1);

namespace Modules\Asset\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Asset\Config\Services as AssetServices;

/**
 * Generate WOFF2 preview derivatives for ready versions that lack one
 * (S3-M06 / AST-S3-09): the bounded batch worker for the preview
 * pipeline. Scheduled HOURLY via app/Config/Tasks.php (the
 * asset:purge-sessions precedent).
 *
 * The use case (GeneratePreviewDerivative) is the engine — this command
 * is a thin CLI pass-through with the batch summary for the operator.
 * Every per-version outcome is a DERIVATIVE fact (generated /
 * unavailable-with-reason / disabled-by-policy) — a preview failure
 * NEVER fails the batch or the master; the operator summary counts the
 * per-status outcomes.
 *
 * @covers S3-M06
 */
final class AssetGeneratePreviewsCommand extends BaseCommand
{
    protected $group       = 'asset';
    protected $name       = 'asset:generate-previews';
    protected $description = 'Generates WOFF2 preview derivatives for ready asset versions that lack one (S3-M06 preview pipeline).';

    protected $usage = 'spark asset:generate-previews';

    /** Batch bound per run (bounded worker — never an unbounded sweep). */
    private const BATCH_LIMIT = 25;

    public function run(array $params): void
    {
        $ids = AssetServices::assetPreviewDerivativeRepository()
            ->findVersionIdsNeedingPreview('woff2-subset', self::BATCH_LIMIT);

        $generated   = 0;
        $unavailable = 0;
        $disabled    = 0;

        foreach ($ids as $versionId) {
            $derivative = AssetServices::generatePreviewDerivative()->handle($versionId);

            match ($derivative->status->value) {
                'generated'   => $generated++,
                'unavailable' => $unavailable++,
                'disabled'    => $disabled++,
                default       => $unavailable++,
            };
        }

        CLI::write(sprintf(
            'Preview derivatives: %d candidate(s) — generated %d, unavailable %d (reasons recorded), disabled %d (policy).',
            count($ids),
            $generated,
            $unavailable,
            $disabled,
        ), $generated > 0 ? 'green' : 'yellow');
    }
}
