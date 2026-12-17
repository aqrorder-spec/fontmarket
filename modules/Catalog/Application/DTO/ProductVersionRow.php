<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\DTO;

/**
 * Readonly row of the product version history (CAT-008 change trace:
 * version, status, change summary, reason, actor, timestamp).
 *
 * @covers CAT-008
 */
final class ProductVersionRow
{
    public function __construct(
        public readonly int $id,
        public readonly int $productId,
        public readonly int $version,
        public readonly string $status,
        public readonly string $changeSummary,
        public readonly ?string $reason,
        public readonly ?int $changedBy,
        public readonly ?string $createdAt,
    ) {
    }

    /**
     * Row shape: product_versions projection.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (int) ($row['product_id'] ?? 0),
            (int) ($row['version'] ?? 1),
            (string) ($row['status'] ?? ''),
            (string) ($row['change_summary'] ?? ''),
            isset($row['reason']) && $row['reason'] !== null ? (string) $row['reason'] : null,
            isset($row['changed_by']) && $row['changed_by'] !== null ? (int) $row['changed_by'] : null,
            isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
        );
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'product_id'     => $this->productId,
            'version'        => $this->version,
            'status'         => $this->status,
            'change_summary' => $this->changeSummary,
            'reason'         => $this->reason,
            'changed_by'     => $this->changedBy,
            'created_at'     => $this->createdAt,
        ];
    }
}
