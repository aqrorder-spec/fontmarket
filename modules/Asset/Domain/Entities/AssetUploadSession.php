<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

use Modules\Asset\Domain\Enums\AssetVisibility;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;

/**
 * Upload session aggregate (PRD §6.8 upload lifecycle; §10.2
 * `asset_upload_sessions`).
 *
 * The session is the machine driver: it owns the FULL lifecycle
 * (initiated..ready / failed / rejected), the server-generated quarantine
 * staging key (STR-002), the client's DECLARED facts, and the pointers to
 * the produced asset/version rows. Asset_versions mirror the machine from
 * `uploaded` onward (STR-006 checkable at both levels).
 *
 * The client's original filename is stored as DISPLAY METADATA ONLY — it is
 * never part of any object key (STR-002 acceptance: "client filenames are
 * never the final key").
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers STR-002 STR-003 STR-005 STR-006
 */
final class AssetUploadSession
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $userId,
        public readonly ?int $assetId,
        public readonly AssetVisibility $finalClass,
        public readonly string $kind,
        public readonly ObjectKey $stagingKey,
        public readonly ?int $declaredSizeBytes,
        public readonly ?string $declaredChecksum,
        public readonly ?string $originalFilename,
        public readonly ?int $productId,
        public readonly UploadStatus $status,
        public readonly ?string $outcomeReason,
        public readonly ?int $versionId,
        public readonly string $expiresAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if (! $this->finalClass->isFinalClass()) {
            throw new \InvalidArgumentException(
                'Upload sessions must target a final visibility class; quarantine-staging is system-internal.',
            );
        }
    }

    /**
     * New session before first persistence: server-generated staging key,
     * TTL-bound expiry (cleanup seam for aborted uploads — STR-005
     * incomplete-upload cleanup groundwork).
     */
    public static function initiate(
        int $userId,
        AssetVisibility $finalClass,
        string $kind,
        ObjectKey $stagingKey,
        ?int $declaredSizeBytes,
        ?string $declaredChecksum,
        ?string $originalFilename,
        ?int $productId,
        string $expiresAt,
    ): self {
        return new self(
            null,
            $userId,
            null,
            $finalClass,
            $kind,
            $stagingKey,
            $declaredSizeBytes,
            $declaredChecksum,
            $originalFilename,
            $productId,
            UploadStatus::INITIATED,
            null,
            null,
            $expiresAt,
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
            userId: (int) $row['user_id'],
            assetId: isset($row['asset_id']) && $row['asset_id'] !== null ? (int) $row['asset_id'] : null,
            finalClass: AssetVisibility::from((string) $row['asset_class']),
            kind: (string) ($row['kind'] ?? ''),
            stagingKey: ObjectKey::fromString((string) $row['staging_key']),
            declaredSizeBytes: isset($row['declared_size_bytes']) && $row['declared_size_bytes'] !== null
                ? (int) $row['declared_size_bytes']
                : null,
            declaredChecksum: $row['declared_checksum'] ?? null,
            originalFilename: $row['original_filename'] ?? null,
            productId: isset($row['product_id']) && $row['product_id'] !== null ? (int) $row['product_id'] : null,
            status: UploadStatus::from((string) $row['status']),
            outcomeReason: $row['outcome_reason'] ?? null,
            versionId: isset($row['asset_version_id']) && $row['asset_version_id'] !== null ? (int) $row['asset_version_id'] : null,
            expiresAt: (string) ($row['expires_at'] ?? ''),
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
     * TransitionGuard + UploadTransitions BEFORE calling — PRD §6.3 note).
     * `outcomeReason` records why a terminal fail state was reached
     * (uploading->failed / scanning|validated->rejected).
     */
    public function withStatus(UploadStatus $to, ?string $outcomeReason = null): self
    {
        return new self(
            $this->id,
            $this->userId,
            $this->assetId,
            $this->finalClass,
            $this->kind,
            $this->stagingKey,
            $this->declaredSizeBytes,
            $this->declaredChecksum,
            $this->originalFilename,
            $this->productId,
            $to,
            $outcomeReason ?? $this->outcomeReason,
            $this->versionId,
            $this->expiresAt,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /** Copy linking the produced asset/version rows at the `uploaded` stage. */
    public function withProduced(int $assetId, int $versionId): self
    {
        return new self(
            $this->id,
            $this->userId,
            $assetId,
            $this->finalClass,
            $this->kind,
            $this->stagingKey,
            $this->declaredSizeBytes,
            $this->declaredChecksum,
            $this->originalFilename,
            $this->productId,
            $this->status,
            $this->outcomeReason,
            $versionId,
            $this->expiresAt,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /** Active (non-terminal) states are shown as session progress in the UI. */
    public function isActive(): bool
    {
        return ! $this->status->isTerminal();
    }

    /**
     * Persistable row shape (model allowed fields only).
     *
     * @return array<string, int|string|null>
     */
    public function toRow(): array
    {
        return [
            'user_id'            => $this->userId,
            'asset_id'           => $this->assetId,
            'asset_class'        => $this->finalClass->value,
            'kind'               => $this->kind,
            'staging_key'        => $this->stagingKey->value,
            'declared_size_bytes' => $this->declaredSizeBytes,
            'declared_checksum'  => $this->declaredChecksum,
            'original_filename'  => $this->originalFilename,
            'product_id'         => $this->productId,
            'status'             => $this->status->value,
            'outcome_reason'     => $this->outcomeReason,
            'asset_version_id'   => $this->versionId,
            'expires_at'         => $this->expiresAt,
        ];
    }

    /**
     * ViewModel-safe array (creator upload area): includes the staging key
     * ONLY for the owner-facing progress view of their own upload — no
     * presigned URLs, no bucket coordinates (PRD §6.8/§12.1 cautions).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'user_id'           => $this->userId,
            'asset_id'          => $this->assetId,
            'asset_class'       => $this->finalClass->value,
            'kind'              => $this->kind,
            'status'            => $this->status->value,
            'outcome_reason'    => $this->outcomeReason,
            'asset_version_id'  => $this->versionId,
            'declared_size_bytes' => $this->declaredSizeBytes,
            'original_filename' => $this->originalFilename,
            'expires_at'        => $this->expiresAt,
        ];
    }
}
