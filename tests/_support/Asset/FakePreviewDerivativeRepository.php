<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\AssetPreviewDerivativeRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetPreviewDerivative;

/**
 * In-memory preview-derivative repository double (S3-M06 lanes).
 *
 * @covers S3-M06
 */
final class FakePreviewDerivativeRepository implements AssetPreviewDerivativeRepositoryInterface
{
    /** @var array<int, AssetPreviewDerivative> */
    public array $rows = [];

    private int $nextId = 1;

    public function insert(AssetPreviewDerivative $derivative): AssetPreviewDerivative
    {
        $stored = new AssetPreviewDerivative(
            $this->nextId++,
            $derivative->assetVersionId,
            $derivative->kind,
            $derivative->status,
            $derivative->objectKey,
            $derivative->checksumSha256,
            $derivative->sizeBytes,
            $derivative->contentType,
            $derivative->reason,
            $derivative->createdAt,
            $derivative->updatedAt,
        );

        $this->rows[(int) $stored->id] = $stored;

        return $stored;
    }

    public function update(AssetPreviewDerivative $derivative): AssetPreviewDerivative
    {
        $this->rows[(int) $derivative->id] = $derivative;

        return $derivative;
    }

    public function findForVersion(int $assetVersionId, string $kind): ?AssetPreviewDerivative
    {
        foreach ($this->rows as $row) {
            if ($row->assetVersionId === $assetVersionId && $row->kind === $kind) {
                return $row;
            }
        }

        return null;
    }

    public function findByObjectKey(string $objectKey): ?AssetPreviewDerivative
    {
        foreach ($this->rows as $row) {
            if ($row->objectKey === $objectKey) {
                return $row;
            }
        }

        return null;
    }

    public function findVersionIdsNeedingPreview(string $kind, int $limit): array
    {
        // The fake cannot answer the cross-table "ready AND uncovered"
        // question — the lanes drive handle() directly; the REAL repository
        // owns that query (see PreviewDerivativeRepositoryTest).
        return [];
    }
}
