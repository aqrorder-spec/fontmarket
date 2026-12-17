<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

use Modules\Asset\Domain\Enums\ScanVerdict;

/**
 * Recorded inspection outcome row (PRD §10.2 `asset_scan_results`; STR-006
 * acceptance: "asset is not `ready` before the inspection process
 * completed" — the passed row IS that completion evidence).
 *
 * Every scanning stage writes exactly one outcome row (pass or reject), so
 * a `ready` version always has a traceable inspection record.
 *
 * @covers STR-006
 */
final class AssetScanResult
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $assetVersionId,
        public readonly string $scanner,
        public readonly ScanVerdict $verdict,
        public readonly ?string $findings,
        public readonly string $scannedAt,
        public readonly ?string $createdAt,
    ) {
    }

    /**
     * New inspection outcome before first persistence.
     */
    public static function record(
        int $assetVersionId,
        string $scanner,
        ScanVerdict $verdict,
        ?string $findings,
        string $scannedAt,
    ): self {
        return new self(null, $assetVersionId, $scanner, $verdict, $findings, $scannedAt, null);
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
            assetVersionId: (int) $row['asset_version_id'],
            scanner: (string) ($row['scanner'] ?? ''),
            verdict: ScanVerdict::from((string) $row['verdict']),
            findings: $row['findings'] ?? null,
            scannedAt: (string) ($row['scanned_at'] ?? ''),
            createdAt: $row['created_at'] ?? null,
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

    public function passed(): bool
    {
        return $this->verdict === ScanVerdict::PASSED;
    }

    /**
     * Persistable row shape (model allowed fields only).
     *
     * @return array<string, int|string|null>
     */
    public function toRow(): array
    {
        return [
            'asset_version_id' => $this->assetVersionId,
            'scanner'          => $this->scanner,
            'verdict'          => $this->verdict->value,
            'findings'         => $this->findings,
            'scanned_at'       => $this->scannedAt,
        ];
    }

    /**
     * ViewModel-safe array (no findings sanitization needed: the scanner
     * seam contract forbids secrets in findings).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'               => $this->id,
            'asset_version_id' => $this->assetVersionId,
            'scanner'          => $this->scanner,
            'verdict'          => $this->verdict->value,
            'findings'         => $this->findings,
            'scanned_at'       => $this->scannedAt,
        ];
    }
}
