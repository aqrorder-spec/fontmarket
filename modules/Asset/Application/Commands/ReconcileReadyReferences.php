<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * S3-M09 (work order §5; AST-S3-07): the ready-reference reconciliation
 * — for every READY version (bounded batch): a MISSING object for a
 * ready row is an ALERT-ONLY audit row (`asset.ready_object_missing`).
 * NEVER a delete, never a DB mutation of the ready state: the
 * referenced-ready-object-never-deleted invariant, made operational.
 *
 * The operator investigates the alert (the DB says ready, the bytes are
 * gone — a storage incident, not a cleanup decision).
 *
 * @covers S3-M09 (AST-S3-07)
 */
final class ReconcileReadyReferences
{
    public function __construct(
        private readonly AssetCleanupJobRepositoryInterface $jobs,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly StorageAdapterInterface $storage,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param int $limit bounded batch per run
     *
     * @return array{checked: int, missing: int}
     */
    public function reconcile(int $limit): array
    {
        $summary = ['checked' => 0, 'missing' => 0];

        foreach ($this->jobs->findReadyVersionIds($limit) as $versionId) {
            $version = $this->versions->findById($versionId);

            if ($version === null) {
                continue;
            }

            $summary['checked']++;

            // sizeBytes: null = missing/indeterminate — the alert lane.
            if ($this->storage->sizeBytes($version->objectKey->value) === null) {
                $summary['missing']++;

                $this->audit->record(
                    'asset.ready_object_missing',
                    'asset_version',
                    $versionId,
                    [
                        'object_key' => $version->objectKey->value,
                        'asset_id'   => $version->assetId,
                        'checked_at' => $this->clock->nowString(),
                    ],
                );
            }
        }

        return $summary;
    }
}
