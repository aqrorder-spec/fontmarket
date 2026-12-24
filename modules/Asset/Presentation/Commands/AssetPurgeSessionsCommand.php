<?php

declare(strict_types=1);

namespace Modules\Asset\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Asset\Config\Services as AssetServices;

/**
 * Purge expired pre-completion upload sessions with their staged bytes
 * (AST-DC-01 — the Asset–S3 Distributed Consistency audit, batch B):
 * the STR-005 "lifecycle/cleanup job" for incomplete uploads.
 *
 * Scheduled surface: HOURLY via app/Config/Tasks.php (the audit prompt's
 * "purgeExpired() belum dijadwalkan" finding — the seam was dead code
 * before this command existed). The use case (PurgeExpiredUploadSessions)
 * is the engine; this command is a thin CLI pass-through with the sweep
 * summary for the operator (cron log evidence).
 *
 * Idempotent + crash-safe: every row delete is conditional (a row that
 * completed between the select and the delete survives), the object
 * deletes are best-effort (a failed delete is logged and retried by the
 * next sweep), and one audit row records each purged session.
 *
 * @covers STR-005 STR-002
 */
final class AssetPurgeSessionsCommand extends BaseCommand
{
    protected $group       = 'asset';
    protected $name       = 'asset:purge-sessions';
    protected $description = 'Purges expired pre-completion upload sessions together with their staged quarantine bytes (STR-005 TTL hygiene).';

    protected $usage = 'spark asset:purge-sessions';

    public function run(array $params): void
    {
        $summary = AssetServices::purgeExpiredUploadSessions()->purge();

        CLI::write(sprintf(
            'Purged %d of %d expired pre-completion upload session(s); staging objects deleted %d, failed %d (retried next sweep).',
            $summary['purged'],
            $summary['candidates'],
            $summary['objects_deleted'],
            $summary['objects_failed'],
        ), $summary['purged'] > 0 ? 'green' : 'yellow');
    }
}
