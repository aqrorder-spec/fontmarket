<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;

/**
 * Immutable asset version (STR-007; PRD §10.2 `asset_versions`, §12.1
 * "keep bucket, region, object key, content type, checksum, size,
 * encryption metadata, and version in the database").
 *
 * Key lifecycle:
 *   - Created at the `uploaded` stage with the quarantine-staging object
 *     key of the received bytes.
 *   - `promoteKey()` rewrites the key to the FINAL class root exactly once,
 *     at the `validated -> ready` transition (promotion). Before `ready`
 *     the version has never been referenced by any transaction, so the
 *     rewrite is safe; from `ready` onward the key is FROZEN FOREVER —
 *     every file change must create a NEW version row with a NEW key.
 *
 * See NEEDS_REVIEW note in the migration docblock: the PRD is silent on
 * whether quarantine objects keep one key end-to-end or are re-keyed at
 * promotion; this module re-keys at promotion so the final key is always
 * minted from content-validated facts (STR-002).
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers STR-002 STR-006 STR-007
 */
final class AssetVersion
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $assetId,
        public readonly int $versionNo,
        public readonly ObjectKey $objectKey,
        public readonly UploadStatus $status,
        public readonly ?string $checksumSha256,
        public readonly ?int $sizeBytes,
        public readonly ?string $contentType,
        public readonly string $storageBucket,
        public readonly ?string $encryption,
        public readonly int $uploadedBy,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($versionNo < 1) {
            throw new \InvalidArgumentException('Version numbers start at 1.');
        }

        if ($this->status === UploadStatus::INITIATED || $this->status === UploadStatus::UPLOADING) {
            throw new \InvalidArgumentException(
                'A version row cannot exist in the pre-receipt session states.',
            );
        }
    }

    /**
     * First/uploaded version state before first persistence: quarantine
     * staging key, measured transport facts (checksum/size may still be
     * refined at the validated stage; the constructor accepts nulls for
     * the transport-only facts known at `uploaded`).
     */
    public static function uploaded(
        int $assetId,
        int $versionNo,
        ObjectKey $stagingKey,
        int $uploadedBy,
        string $storageBucket,
    ): self {
        return new self(
            null,
            $assetId,
            $versionNo,
            $stagingKey,
            UploadStatus::UPLOADED,
            null,
            null,
            null,
            $storageBucket,
            null,
            $uploadedBy,
            null,
            null,
        );
    }

    /**
     * Repository hydration seam (::fromRow).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            assetId: (int) $row['asset_id'],
            versionNo: (int) $row['version_no'],
            objectKey: ObjectKey::fromString((string) $row['object_key']),
            status: UploadStatus::from((string) $row['status']),
            checksumSha256: $row['checksum_sha256'] ?? null,
            sizeBytes: isset($row['size_bytes']) && $row['size_bytes'] !== null ? (int) $row['size_bytes'] : null,
            contentType: $row['content_type'] ?? null,
            storageBucket: (string) ($row['storage_bucket'] ?? 'local'),
            encryption: $row['encryption'] ?? null,
            uploadedBy: (int) $row['uploaded_by'],
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /**
     * CI4 4.7 DataConverter seam (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * Immutable state copy (the caller validated the transition through
     * TransitionGuard + UploadTransitions BEFORE calling this — PRD §6.3 note).
     */
    public function withStatus(UploadStatus $to): self
    {
        return new self(
            $this->id,
            $this->assetId,
            $this->versionNo,
            $this->objectKey,
            $to,
            $this->checksumSha256,
            $this->sizeBytes,
            $this->contentType,
            $this->storageBucket,
            $this->encryption,
            $this->uploadedBy,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * Promotion (validated -> ready): rewrite the quarantine key to the
     * FINAL class key and freeze. Guarded to pre-ready states only — a
     * `ready` version's key can never be rewritten (STR-007); updates mint
     * a whole new version row via uploaded().
     */
    public function promoteKey(ObjectKey $finalKey, string $contentType, string $checksum, int $sizeBytes, ?string $encryption): self
    {
        if ($this->status === UploadStatus::READY) {
            throw new \LogicException(
                'Ready version keys are frozen (STR-007); an update must create a new version.',
            );
        }

        if (! $this->objectKey->isQuarantined()) {
            throw new \LogicException('Only a quarantined key can be promoted to a final root.');
        }

        return new self(
            $this->id,
            $this->assetId,
            $this->versionNo,
            $finalKey,
            UploadStatus::READY,
            $checksum,
            $sizeBytes,
            $contentType,
            $this->storageBucket,
            $encryption,
            $this->uploadedBy,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * Enrich the measured facts after content validation while still
     * pre-ready (transport facts captured at the validated stage; the
     * status itself is changed by the caller via withStatus/promoteKey).
     */
    public function withMeasuredFacts(?string $checksum, ?int $sizeBytes, ?string $contentType): self
    {
        if ($this->status === UploadStatus::READY) {
            throw new \LogicException('Ready version facts are frozen (STR-007).');
        }

        return new self(
            $this->id,
            $this->assetId,
            $this->versionNo,
            $this->objectKey,
            $this->status,
            $checksum ?? $this->checksumSha256,
            $sizeBytes ?? $this->sizeBytes,
            $contentType ?? $this->contentType,
            $this->storageBucket,
            $this->encryption,
            $this->uploadedBy,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    public function isReady(): bool
    {
        return $this->status === UploadStatus::READY;
    }

    /**
     * Persistable row shape (model allowed fields only).
     *
     * @return array<string, int|string|null>
     */
    public function toRow(): array
    {
        return [
            'asset_id'        => $this->assetId,
            'version_no'      => $this->versionNo,
            'object_key'      => $this->objectKey->value,
            'status'          => $this->status->value,
            'checksum_sha256' => $this->checksumSha256,
            'size_bytes'      => $this->sizeBytes,
            'content_type'    => $this->contentType,
            'storage_bucket'  => $this->storageBucket,
            'encryption'      => $this->encryption,
            'uploaded_by'     => $this->uploadedBy,
        ];
    }

    /**
     * ViewModel-safe array (creator upload area): carries NO object key —
     * storage coordinates stay server-held (PRD §6.8 download cautions).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'asset_id'       => $this->assetId,
            'version_no'     => $this->versionNo,
            'status'         => $this->status->value,
            'checksum_sha256' => $this->checksumSha256,
            'size_bytes'     => $this->sizeBytes,
            'content_type'   => $this->contentType,
            'uploaded_by'   => $this->uploadedBy,
            'created_at'     => $this->createdAt,
        ];
    }
}
