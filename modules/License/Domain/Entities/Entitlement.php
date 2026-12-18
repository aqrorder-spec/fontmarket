<?php

declare(strict_types=1);

namespace Modules\License\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\License\Domain\Enums\EntitlementStatus;

/**
 * Buyer entitlement (LIC-003): issued exactly once per paid order item
 * (order_item_id UNIQUE — invariant 6), pointing at the buyer, the order,
 * the product, the pinned asset version and the purchase-time license
 * snapshot.
 *
 * Status changes NEVER delete or rewrite history: the current state lives
 * here, the transition trail lives in audit_logs (append-only) plus the
 * license.entitlement_status_changed event (LIC-005).
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers LIC-003 LIC-005
 */
final class Entitlement
{
    public const STATUS_REASON_MAX_LENGTH = 191;

    private function __construct(
        public readonly ?int $id,
        public readonly int $buyerId,
        public readonly int $orderId,
        public readonly int $orderItemId,
        public readonly int $productId,
        public readonly ?int $assetVersionId,
        public readonly int $licenseSnapshotId,
        public readonly EntitlementStatus $status,
        public readonly ?string $statusReason,
        public readonly ?DateTimeImmutable $statusChangedAt,
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
    ) {
        if ($buyerId <= 0 || $orderId <= 0 || $orderItemId <= 0 || $productId <= 0) {
            throw new InvalidArgumentException('Entitlement identity references must be positive.');
        }

        if ($statusReason !== null && strlen($statusReason) > self::STATUS_REASON_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'status_reason must be at most ' . self::STATUS_REASON_MAX_LENGTH . ' characters.',
            );
        }
    }

    /**
     * New entitlement at issuance (LIC-003): active by default. The
     * license_snapshot_id is filled by the repository once the paired
     * license_snapshots row is persisted in the same transaction.
     */
    public static function issue(
        int $buyerId,
        int $orderId,
        int $orderItemId,
        int $productId,
        ?int $assetVersionId,
        int $licenseSnapshotId = 0,
    ): self {
        return new self(
            id: null,
            buyerId: $buyerId,
            orderId: $orderId,
            orderItemId: $orderItemId,
            productId: $productId,
            assetVersionId: $assetVersionId,
            licenseSnapshotId: $licenseSnapshotId,
            status: EntitlementStatus::ACTIVE,
            statusReason: null,
            statusChangedAt: null,
            createdAt: null,
            updatedAt: null,
        );
    }

    /** Row shape for persistence/reconstruction (statuses are raw strings). */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            buyerId: (int) ($row['buyer_id'] ?? 0),
            orderId: (int) ($row['order_id'] ?? 0),
            orderItemId: (int) ($row['order_item_id'] ?? 0),
            productId: (int) ($row['product_id'] ?? 0),
            assetVersionId: isset($row['asset_version_id']) ? (int) $row['asset_version_id'] : null,
            licenseSnapshotId: (int) ($row['license_snapshot_id'] ?? 0),
            status: EntitlementStatus::from((string) ($row['status'] ?? EntitlementStatus::ACTIVE->value)),
            statusReason: isset($row['status_reason']) ? (string) $row['status_reason'] : null,
            statusChangedAt: self::toDateTime($row['status_changed_at'] ?? null),
            createdAt: self::toDateTime($row['created_at'] ?? null),
            updatedAt: self::toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * Modified copy after an authorized, guarded status transition
     * (LIC-005). Caller validated the transition through TransitionGuard
     * on EntitlementStatus::MAP — never trust the entity to re-check.
     */
    public function withStatus(
        EntitlementStatus $to,
        ?string $reason,
        ?DateTimeImmutable $changedAt,
    ): self {
        return new self(
            $this->id,
            $this->buyerId,
            $this->orderId,
            $this->orderItemId,
            $this->productId,
            $this->assetVersionId,
            $this->licenseSnapshotId,
            $to,
            $reason,
            $changedAt,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /** @return array<string, string|int|null> persistable row (status as value) */
    public function toRow(): array
    {
        return [
            'buyer_id'           => $this->buyerId,
            'order_id'           => $this->orderId,
            'order_item_id'      => $this->orderItemId,
            'product_id'         => $this->productId,
            'asset_version_id'   => $this->assetVersionId,
            'license_snapshot_id' => $this->licenseSnapshotId,
            'status'             => $this->status->value,
            'status_reason'      => $this->statusReason,
            'status_changed_at'  => $this->statusChangedAt?->format('Y-m-d H:i:s'),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'                  => $this->id,
            'buyer_id'            => $this->buyerId,
            'order_id'            => $this->orderId,
            'order_item_id'       => $this->orderItemId,
            'product_id'          => $this->productId,
            'asset_version_id'    => $this->assetVersionId,
            'license_snapshot_id' => $this->licenseSnapshotId,
            'status'              => $this->status->value,
            'status_reason'       => $this->statusReason,
            'status_changed_at'   => $this->statusChangedAt?->format('Y-m-d H:i:s'),
            'created_at'          => $this->createdAt?->format('Y-m-d H:i:s'),
        ];
    }

    public function isOwnedBy(int $userId): bool
    {
        return $this->buyerId === $userId;
    }

    private static function toDateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof DateTimeImmutable ? $value : new DateTimeImmutable((string) $value);
    }
}
