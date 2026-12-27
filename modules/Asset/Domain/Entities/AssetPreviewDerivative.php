<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;

/**
 * A preview derivative row (S3-M06 / AST-S3-09): the immutable parent
 * linkage + the derived object facts. The derivative is a DISTINCT
 * derived asset — its object lives under the derived/ root, NEVER
 * under private-master/ (the master stays private; the preview route
 * can never resolve a master through this row).
 *
 * One row per (asset_version_id, kind) — the unique key; a failed
 * (unavailable) row is the SAME row that later recovers to generated
 * (idempotent regeneration, no duplicate objects).
 *
 * @covers S3-M06
 */
final class AssetPreviewDerivative
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $assetVersionId,
        public readonly string $kind,
        public readonly PreviewDerivativeStatus $status,
        public readonly ?string $objectKey,
        public readonly ?string $checksumSha256,
        public readonly ?int $sizeBytes,
        public readonly ?string $contentType,
        public readonly ?string $reason,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
    }

    /** Repository hydration seam. */
    public static function fromRow(array $row): self
    {
        return new self(
            isset($row['id']) ? (int) $row['id'] : null,
            (int) $row['asset_version_id'],
            (string) $row['kind'],
            PreviewDerivativeStatus::from((string) $row['status']),
            $row['object_key'] ?? null,
            $row['checksum_sha256'] ?? null,
            isset($row['size_bytes']) ? (int) $row['size_bytes'] : null,
            $row['content_type'] ?? null,
            $row['reason'] ?? null,
            $row['created_at'] ?? null,
            $row['updated_at'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    public function toRow(): array
    {
        return [
            'asset_version_id' => $this->assetVersionId,
            'kind'             => $this->kind,
            'status'           => $this->status->value,
            'object_key'       => $this->objectKey,
            'checksum_sha256'  => $this->checksumSha256,
            'size_bytes'       => $this->sizeBytes,
            'content_type'     => $this->contentType,
            'reason'           => $this->reason,
            'created_at'       => $this->createdAt,
            'updated_at'      => $this->updatedAt,
        ];
    }
}
