<?php

declare(strict_types=1);

namespace Modules\Asset\Application\DTO;

/**
 * Upload-session progress row for the creator upload area.
 *
 * ViewModel-safe: includes the declared filename (display metadata the
 * owner themselves supplied — STR-002 forbids it as a KEY, not as a label)
 * and the machine status + outcome reason; never includes presigned URLs
 * or bucket coordinates.
 *
 * @covers STR-002 STR-006
 */
final readonly class UploadSessionProgress
{
    public function __construct(
        public readonly int $id,
        public readonly string $status,
        public readonly string $assetClass,
        public readonly string $kind,
        public readonly ?string $originalFilename,
        public readonly ?int $declaredSizeBytes,
        public readonly ?string $outcomeReason,
        public readonly ?int $assetVersionId,
        public readonly string $expiresAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            status: (string) $row['status'],
            assetClass: (string) $row['asset_class'],
            kind: (string) $row['kind'],
            originalFilename: $row['original_filename'] ?? null,
            declaredSizeBytes: isset($row['declared_size_bytes']) && $row['declared_size_bytes'] !== null
                ? (int) $row['declared_size_bytes']
                : null,
            outcomeReason: $row['outcome_reason'] ?? null,
            assetVersionId: isset($row['asset_version_id']) && $row['asset_version_id'] !== null
                ? (int) $row['asset_version_id']
                : null,
            expiresAt: (string) ($row['expires_at'] ?? ''),
        );
    }

    /** @return array<string, mixed> ViewModel-ready array. */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'status'             => $this->status,
            'asset_class'        => $this->assetClass,
            'kind'               => $this->kind,
            'original_filename'  => $this->originalFilename,
            'declared_size_bytes' => $this->declaredSizeBytes,
            'outcome_reason'     => $this->outcomeReason,
            'asset_version_id'   => $this->assetVersionId,
            'expires_at'         => $this->expiresAt,
        ];
    }
}
