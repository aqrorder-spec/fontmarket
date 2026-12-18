<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

use Modules\Asset\Domain\Enums\AssetVisibility;

/**
 * Asset aggregate root (PRD §6.8 "Pemisahan asset", §10.2 `assets`).
 *
 * The row anchors the owner, the intended FINAL visibility class and the
 * `kind` (font file, cover, readme, source bundle, ...). Lifecycle state is
 * NOT denormalized onto this row: the authoritative per-version machine
 * lives on asset_versions (STR-006 is a version-level invariant), and
 * `currentVersionId` points at the promoted version once one exists.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers STR-001 STR-007
 */
final class Asset
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $ownerId,
        public readonly AssetVisibility $assetClass,
        public readonly string $kind,
        public readonly ?int $currentVersionId,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if (! $this->assetClass->isFinalClass()) {
            throw new \InvalidArgumentException(
                'An asset row cannot be created with the quarantine-staging class.',
            );
        }

        if ($kind === '' || strlen($kind) > 64) {
            throw new \InvalidArgumentException('Asset kind must be 1..64 characters.');
        }
    }

    /**
     * New asset state before first persistence (id null, no current version —
     * currentVersionId is set only when a version is promoted to ready).
     */
    public static function draft(int $ownerId, AssetVisibility $assetClass, string $kind): self
    {
        return new self(null, $ownerId, $assetClass, $kind, null, null, null);
    }

    /**
     * Repository hydration seam (::fromRow, CONVENTIONS.md DTO naming).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            ownerId: (int) $row['user_id'],
            assetClass: AssetVisibility::from((string) $row['asset_class']),
            kind: (string) ($row['kind'] ?? ''),
            currentVersionId: isset($row['current_version_id']) && $row['current_version_id'] !== null
                ? (int) $row['current_version_id']
                : null,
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
     * Immutable copy pointing at the promoted (ready) version. Only the
     * promotion use case may call this — and only after the version row has
     * actually reached `ready` (STR-006/STR-007: the pointer never targets
     * a non-ready version).
     */
    public function withCurrentVersion(int $versionId): self
    {
        return new self(
            $this->id,
            $this->ownerId,
            $this->assetClass,
            $this->kind,
            $versionId,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /** True when this asset already has a promoted, ready current version. */
    public function hasCurrentVersion(): bool
    {
        return $this->currentVersionId !== null;
    }

    /**
     * Persistable row shape (model allowed fields only; id/timestamps are
     * framework-managed).
     *
     * @return array<string, int|string>
     */
    public function toRow(): array
    {
        return [
            'user_id'           => $this->ownerId,
            'asset_class'       => $this->assetClass->value,
            'kind'              => $this->kind,
            'current_version_id' => $this->currentVersionId,
        ];
    }

    /**
     * ViewModel-safe array (creator upload area). Deliberately carries NO
     * object key / storage coordinates — keys stay server-held (PRD §6.8
     * download cautions; STR-002).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'user_id'            => $this->ownerId,
            'asset_class'        => $this->assetClass->value,
            'kind'               => $this->kind,
            'current_version_id' => $this->currentVersionId,
            'created_at'         => $this->createdAt,
        ];
    }
}
