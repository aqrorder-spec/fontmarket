<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Entities;

/**
 * One immutable version snapshot row of a product (CAT-008: changes after
 * publish — and, for traceability, every earlier product write — land as
 * product_versions rows that can be traced).
 *
 * History rows are immutable: created_at only, no updated_at, no soft
 * deletes (records preserved, PRD §10.6). The moderation/store reason for
 * state transitions is stored here (reason column) per the PRD §6.3 note.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers CAT-007 CAT-008
 */
final class ProductVersion
{
    public const SUMMARY_MAX_LENGTH = 255;

    private function __construct(
        public readonly ?int $id,
        public readonly int $productId,
        public readonly int $version,
        public readonly string $statusValue,
        public readonly string $snapshot,
        public readonly string $changeSummary,
        public readonly ?string $reason,
        public readonly ?int $changedBy,
        public readonly ?string $createdAt,
    ) {
        if ($version < 1) {
            throw new \InvalidArgumentException('Version must start at 1.');
        }

        if ($changeSummary === '' || strlen($changeSummary) > self::SUMMARY_MAX_LENGTH) {
            throw new \InvalidArgumentException(
                'Change summary must be 1..' . self::SUMMARY_MAX_LENGTH . ' characters.',
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            productId: (int) ($row['product_id'] ?? 0),
            version: (int) ($row['version'] ?? 1),
            statusValue: (string) ($row['status'] ?? ''),
            snapshot: (string) ($row['snapshot'] ?? ''),
            changeSummary: (string) ($row['change_summary'] ?? ''),
            reason: isset($row['reason']) && $row['reason'] !== null ? (string) $row['reason'] : null,
            changedBy: isset($row['changed_by']) && $row['changed_by'] !== null ? (int) $row['changed_by'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * New snapshot row for version $version of $productId. The snapshot is
     * the JSON document produced by the ProductSnapshotAssembler; the
     * createdAt stamp is written by the repository inside the caller's
     * transaction.
     *
     * @param array<string, mixed>|null $snapshot decoded or raw JSON string
     */
    public static function record(
        int $productId,
        int $version,
        string $statusValue,
        string $snapshotJson,
        string $changeSummary,
        ?string $reason = null,
        ?int $changedBy = null,
    ): self {
        return new self(null, $productId, $version, $statusValue, $snapshotJson, $changeSummary, $reason, $changedBy, null);
    }

    /**
     * @return array<string, string|int|null>
     */
    public function toRow(): array
    {
        return [
            'product_id'     => $this->productId,
            'version'        => $this->version,
            'status'         => $this->statusValue,
            'snapshot'       => $this->snapshot,
            'change_summary' => $this->changeSummary,
            'reason'         => $this->reason,
            'changed_by'     => $this->changedBy,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload (snapshot stays
     * as raw JSON string for the versions table view)
     */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'product_id'     => $this->productId,
            'version'        => $this->version,
            'status'         => $this->statusValue,
            'snapshot'       => $this->snapshot,
            'change_summary' => $this->changeSummary,
            'reason'         => $this->reason,
            'changed_by'     => $this->changedBy,
            'created_at'     => $this->createdAt,
        ];
    }
}
