<?php

declare(strict_types=1);

namespace Modules\Asset\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Asset\Infrastructure\Adapters\Storage\TemporaryWorkspace;

/**
 * Crash recovery for the bounded materialization workspace (S3-M03,
 * AST-S3-05): workers killed mid-download leave DB-anchorless fm-s3-*
 * temp files behind (the bounded workspace's budget is per-PROCESS, so
 * a dead worker's slot never comes back and its file has no owner).
 * This sweep removes exactly the fm-s3-* materializations older than
 * the TTL; fresh files (in-flight materializations) and foreign temp
 * files are never touched.
 *
 * Scheduled surface: HOURLY via app/Config/Tasks.php — the same hygiene
 * cadence as asset:purge-sessions (STR-005). Idempotent + safe to re-run;
 * the returned count is the cron-log evidence.
 *
 * @covers S3-M03 (AST-S3-05 crash recovery)
 */
final class AssetSweepTempFilesCommand extends BaseCommand
{
    protected $group       = 'asset';
    protected $name       = 'asset:sweep-temp-files';
    protected $description = 'Sweeps stale materialized temp files left by crashed workers (S3-M03 crash recovery).';

    protected $usage = 'spark asset:sweep-temp-files [ttlSeconds]';

    protected $arguments = [
        'ttlSeconds' => 'Age threshold before a fm-s3-* materialization counts as stale (default 3600).',
    ];

    public function run(array $params): void
    {
        $ttl = (int) ($params[0] ?? 3600);

        if ($ttl < 60) {
            $ttl = 3600;
        }

        $swept = TemporaryWorkspace::sweepStale($ttl);

        CLI::write(sprintf(
            'Swept %d stale materialization(s) older than %d seconds; the bounded workspace crash-recovery pass is complete.',
            $swept,
            $ttl,
        ), $swept > 0 ? 'green' : 'yellow');
    }
}
