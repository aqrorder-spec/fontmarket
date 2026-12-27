<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\AssetPreviewDerivativeRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetPreviewDerivative;
use Modules\Asset\Infrastructure\Models\AssetPreviewDerivativesModel;

/**
 * CI4 query-builder repository for asset_preview_derivatives (S3-M06 /
 * AST-S3-09). insert() stamps created_at; update() stamps updated_at
 * (the unavailable -> generated recovery keeps the SAME row — the
 * unique (asset_version_id, kind) key).
 *
 * The needing-preview selection is a NOT EXISTS join over the ready
 * versions — non-ready versions are never selected (only a promoted
 * master can have a preview).
 *
 * @covers S3-M06
 */
final class DatabaseAssetPreviewDerivativeRepository implements AssetPreviewDerivativeRepositoryInterface
{
    private const PROJECTION = 'id, asset_version_id, kind, status, object_key, checksum_sha256, size_bytes, content_type, reason, created_at, updated_at';

    public function __construct(
        private readonly AssetPreviewDerivativesModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insert(AssetPreviewDerivative $derivative): AssetPreviewDerivative
    {
        $row = $derivative->toRow();
        $row['created_at'] = $this->clock->nowString();

        $this->model->insert($row, true);

        return $this->findForVersion($derivative->assetVersionId, $derivative->kind)
            ?? throw new \RuntimeException('Inserted preview derivative could not be re-read.');
    }

    public function update(AssetPreviewDerivative $derivative): AssetPreviewDerivative
    {
        if ($derivative->id === null) {
            throw new \RuntimeException('A preview derivative update requires a persisted row id.');
        }

        $row = $derivative->toRow();
        $row['updated_at'] = $this->clock->nowString();

        $this->model->builder()
            ->where('id', $derivative->id)
            ->update($row);

        return $this->findForVersion($derivative->assetVersionId, $derivative->kind)
            ?? throw new \RuntimeException('Updated preview derivative could not be re-read.');
    }

    public function findForVersion(int $assetVersionId, string $kind): ?AssetPreviewDerivative
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('asset_version_id', $assetVersionId)
            ->where('kind', $kind)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetPreviewDerivative::fromRow($row);
    }

    public function findByObjectKey(string $objectKey): ?AssetPreviewDerivative
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('object_key', $objectKey)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetPreviewDerivative::fromRow($row);
    }

    public function findVersionIdsNeedingPreview(string $kind, int $limit): array
    {
        $db           = $this->model->db();
        $derivatives = $db->escapeIdentifiers($db->DBPrefix . 'asset_preview_derivatives');
        $versions     = $db->escapeIdentifiers($db->DBPrefix . 'asset_versions');
        $assets       = $db->escapeIdentifiers($db->DBPrefix . 'assets');

        // S3-M13-A: the candidate narrowing joins the parent asset and
        // restricts to FONT masters — a source-bundle/readme/license
        // attachment is never preview material at the query layer (the
        // use case's own guard remains the enforcement).
        $rows = $db->query(
            'SELECT v.id AS version_id FROM ' . $versions . ' v'
            . ' INNER JOIN ' . $assets . ' a ON a.id = v.asset_id'
            . ' WHERE v.status = ? AND a.kind = ? AND NOT EXISTS ('
            . 'SELECT 1 FROM ' . $derivatives . ' d'
            . ' WHERE d.asset_version_id = v.id AND d.kind = ?'
            . ') ORDER BY v.id ASC LIMIT ' . max(1, $limit),
            ['ready', 'font-file', $kind],
        )->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['version_id'], $rows);
    }
}
