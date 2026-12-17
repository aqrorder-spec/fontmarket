<?php

declare(strict_types=1);

namespace Modules\Asset\Application\DTO;

/**
 * Creator-area asset summary row (read side of the upload area listing).
 *
 * ViewModel-safe: carries NO object keys or storage coordinates (keys stay
 * server-held — PRD §6.8/§12.1).
 *
 * @covers STR-001 STR-006
 */
final readonly class AssetSummary
{
    public function __construct(
        public readonly int $id,
        public readonly string $assetClass,
        public readonly string $kind,
        public readonly ?int $currentVersionId,
        /** Machine status of the LATEST version (progress surface). */
        public readonly string $latestStatus,
        public readonly int $versionCount,
        public readonly ?string $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row projection row from the read query
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            assetClass: (string) $row['asset_class'],
            kind: (string) $row['kind'],
            currentVersionId: isset($row['current_version_id']) && $row['current_version_id'] !== null
                ? (int) $row['current_version_id']
                : null,
            latestStatus: (string) ($row['latest_status'] ?? ''),
            versionCount: (int) ($row['version_count'] ?? 0),
            createdAt: $row['created_at'] ?? null,
        );
    }

    /** @return array<string, mixed> ViewModel-ready array. */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'asset_class'        => $this->assetClass,
            'kind'               => $this->kind,
            'current_version_id' => $this->currentVersionId,
            'latest_status'      => $this->latestStatus,
            'version_count'      => $this->versionCount,
            'created_at'         => $this->createdAt,
        ];
    }
}
