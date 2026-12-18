<?php

declare(strict_types=1);

namespace Modules\Asset\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Modules\Asset\Config\Services as AssetServices;

/**
 * Upload-session queue drain: `spark asset:process-queue` (wave-6
 * integration — PLAN step 19 / Config\Tasks reconciliation).
 *
 * Config\Tasks schedules 'asset:process-queue' every minute (ADR-0004),
 * but the MVP upload flow processes sessions synchronously inside
 * CompleteUploadSession — so under normal operation this command finds
 * NOTHING to do. It exists for owner deployments where a crash (or a
 * future queue-backed upload pipeline) leaves sessions parked mid-machine:
 * it drains every upload session stuck in a pre-ready, non-terminal state
 * by handing it back to the normal use case (ProcessUploadSession::handle),
 * which walks the remaining machine stages and is idempotent (READY
 * short-circuits; terminal states raise and are skipped per row).
 *
 * Per-row isolation: one poisoned session (storage error, terminal-state
 * replay, etc.) is logged and skipped — the drain continues (invariant 14:
 * idempotent, crash-safe workers).
 *
 * Actor note: ProcessUploadSession::handle authorizes the actor with
 * Permissions::ASSETS_UPLOAD and scopes the session lookup to the actor's
 * user id (IDOR). The worker therefore synthesizes a per-row actor FOR THE
 * SESSION OWNER carrying exactly that one permission — the same grant the
 * owner held when uploading; it never mints broader rights.
 *
 * Read-only selection + projection constants live in THIS file
 * (Search-module precedent: CLI projections own their column/state
 * lists); all writes happen inside the normal use case.
 *
 * @covers STR-004 STR-006 STR-007
 */
final class AssetProcessQueueCommand extends BaseCommand
{
    /**
     * Upload-session states that still have machine work to do (pre-ready,
     * non-terminal): the tail CompleteUploadSession walks through the
     * ProcessUploadSession use case. 'initiated'/'uploading' are excluded
     * (bytes not staged yet — CompleteUploadSession owns those);
     * 'ready'/'failed'/'rejected' are terminal.
     */
    private const PENDING_STATES = ['uploaded', 'quarantined', 'scanning', 'validated'];

    /** @var string */
    protected $group = 'asset';

    /** @var string MUST match the scheduled command in Config\Tasks exactly. */
    protected $name = 'asset:process-queue';

    /** @var string */
    protected $description = 'Drain upload sessions stuck in processing-pending states through the normal inspection pipeline (STR-006).';

    /** @var list<string> */
    protected $usage = [
        'spark asset:process-queue',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params): void
    {
        $rows = db()->table('asset_upload_sessions')
            ->select('id, user_id')
            ->whereIn('status', self::PENDING_STATES)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        if ($rows === []) {
            CLI::write('Asset queue: no sessions pending (MVP drains synchronously at completion).', 'yellow');

            return;
        }

        $drained = 0;

        foreach ($rows as $row) {
            $sessionId = (int) $row['id'];
            $ownerId   = (int) ($row['user_id'] ?? 0);

            if ($ownerId <= 0) {
                // Defensive: a session without a resolvable owner cannot pass the IDOR gate.
                log_message('error', sprintf('[asset:process-queue] session %d has no owner; skipped.', $sessionId));

                continue;
            }

            try {
                AssetServices::processUploadSession()->handle($this->actorFor($ownerId), $sessionId);
                $drained++;
            } catch (\Throwable $e) {
                // Per-row isolation: log, skip, keep draining.
                log_message('error', sprintf(
                    '[asset:process-queue] session %d failed: %s',
                    $sessionId,
                    $e->getMessage(),
                ));
            }
        }

        CLI::write(sprintf('Asset queue: drained %d of %d pending session(s).', $drained, count($rows)), 'green');
    }

    /**
     * Per-row actor FOR the session owner (class docblock): the worker
     * inherits exactly the owner's upload grant so the use case's
     * authorization + IDOR gates stay in force.
     */
    private function actorFor(int $ownerId): ActorContext
    {
        return new ActorContext(
            $ownerId,
            'asset-queue-worker@fontmarket.invalid',
            [],
            [Permissions::ASSETS_UPLOAD],
            'asset-queue-' . bin2hex(random_bytes(8)),
        );
    }
}
