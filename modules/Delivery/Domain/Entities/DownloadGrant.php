<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Entities;

use Modules\Delivery\Domain\Enums\GrantStatus;

/**
 * Immutable download-grant row (STR-008; PRD §10.3 `download_grants`): one
 * issued temporary access — entitlement + asset version + buyer + the
 * SERVER-HELD object key + delivery posture + short-TTL expiry.
 *
 * Lifecycle: created as `issued` (::issue), then TransitionGuard-guarded
 * transitions to redeemed/expired/revoked (GrantStatus::MAP) through the
 * application use cases; the entity is never mutated in place — state
 * changes produce copies (::withStatus) and repositories persist them.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers STR-008
 */
final class DownloadGrant
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $grantRef,
        public readonly int $entitlementId,
        public readonly int $buyerId,
        public readonly int $assetVersionId,
        public readonly string $objectKey,
        public readonly string $deliveryMode,
        public readonly ?string $url,
        public readonly GrantStatus $status,
        public readonly int $attempts,
        public readonly string $expiresAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($deliveryMode !== 'presigned' && $deliveryMode !== 'proxied') {
            throw new \InvalidArgumentException(
                sprintf('Unknown delivery mode "%s" (presigned|proxied).', $deliveryMode),
            );
        }

        if ($expiresAt === '') {
            throw new \InvalidArgumentException('A grant must carry a non-empty expiry.');
        }
    }

    /**
     * New issued grant (the only construction path the application layer
     * uses; every later state arrives via withStatus through the guard).
     */
    public static function issue(
        string $grantRef,
        int $entitlementId,
        int $buyerId,
        int $assetVersionId,
        string $objectKey,
        string $deliveryMode,
        ?string $url,
        string $expiresAt,
    ): self {
        return new self(
            null,
            $grantRef,
            $entitlementId,
            $buyerId,
            $assetVersionId,
            $objectKey,
            $deliveryMode,
            $url,
            GrantStatus::ISSUED,
            0,
            $expiresAt,
            null,
            null,
        );
    }

    /**
     * Repository hydration seam.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            grantRef: (string) ($row['grant_ref'] ?? ''),
            entitlementId: (int) ($row['entitlement_id'] ?? 0),
            buyerId: (int) ($row['buyer_id'] ?? 0),
            assetVersionId: (int) ($row['asset_version_id'] ?? 0),
            objectKey: (string) ($row['object_key'] ?? ''),
            deliveryMode: (string) ($row['delivery_mode'] ?? 'proxied'),
            url: $row['url'] ?? null,
            status: GrantStatus::from((string) ($row['status'] ?? 'issued')),
            attempts: (int) ($row['attempts'] ?? 0),
            expiresAt: (string) ($row['expires_at'] ?? ''),
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /**
     * Immutable state copy (the caller validated the transition through
     * TransitionGuard + GrantStatus::MAP BEFORE calling this — PRD §6.3).
     */
    public function withStatus(GrantStatus $to): self
    {
        return new self(
            $this->id,
            $this->grantRef,
            $this->entitlementId,
            $this->buyerId,
            $this->assetVersionId,
            $this->objectKey,
            $this->deliveryMode,
            $this->url,
            $to,
            $this->attempts,
            $this->expiresAt,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * Post-insert identity copy (repository assigns the persisted id +
     * clock-stamped timestamps; the entity itself stays immutable).
     */
    public function withIdentity(int $id, string $createdAt, string $updatedAt): self
    {
        return new self(
            $id,
            $this->grantRef,
            $this->entitlementId,
            $this->buyerId,
            $this->assetVersionId,
            $this->objectKey,
            $this->deliveryMode,
            $this->url,
            $this->status,
            $this->attempts,
            $this->expiresAt,
            $createdAt,
            $updatedAt,
        );
    }

    /**
     * Persistable row shape (model allowed fields only).
     *
     * @return array<string, int|string|null>
     */
    public function toRow(): array
    {
        return [
            'grant_ref'       => $this->grantRef,
            'entitlement_id'  => $this->entitlementId,
            'buyer_id'        => $this->buyerId,
            'asset_version_id' => $this->assetVersionId,
            'object_key'      => $this->objectKey,
            'delivery_mode'   => $this->deliveryMode,
            'url'             => $this->url,
            'status'          => $this->status->value,
            'attempts'        => $this->attempts,
            'expires_at'      => $this->expiresAt,
            'created_at'      => $this->createdAt,
            'updated_at'      => $this->updatedAt,
        ];
    }

    /**
     * ViewModel-safe array (buyer download area): carries NEITHER the
     * server-held object key NOR the presigned URL — a presigned URL is a
     * bearer credential until expiry and storage coordinates stay
     * server-held (PRD §6.8/§6.12).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'grant_ref'         => $this->grantRef,
            'entitlement_id'    => $this->entitlementId,
            'buyer_id'          => $this->buyerId,
            'asset_version_id'  => $this->assetVersionId,
            'delivery_mode'     => $this->deliveryMode,
            'status'            => $this->status->value,
            'attempts'          => $this->attempts,
            'expires_at'        => $this->expiresAt,
            'created_at'        => $this->createdAt,
        ];
    }

    /**
     * TTL-elapsed check against a wall-clock moment (repository timestamps
     * are naive DB strings; both sides compare in the same DB timezone
     * convention).
     */
    public function expiredAt(\DateTimeImmutable $now): bool
    {
        return new \DateTimeImmutable($this->expiresAt) < $now;
    }
}
