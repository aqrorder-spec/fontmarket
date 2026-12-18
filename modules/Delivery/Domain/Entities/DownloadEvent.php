<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Entities;

/**
 * Immutable download-lifecycle event row (STR-009; PRD §10.3
 * `download_events`): the minimum recorded data — entitlement, asset
 * version, timestamp, result — plus reasonable risk metadata (buyer id +
 * correlation id).
 *
 * One row per lifecycle outcome:
 *   granted — a temporary access was issued (a download_grants row exists);
 *   denied  — no entitlement / policy denial (recorded BEFORE the throw,
 *             STR-008 acceptance);
 *   redeemed— the buyer consumed a grant through the proxied stream;
 *   expired — TTL elapsed (lazy at redemption or swept by
 *             delivery:expire-grants);
 *   revoked — forced invalidation;
 *   error   — operational failure on an otherwise valid request.
 *
 * Append-only: rows are never updated or deleted by the module.
 *
 * @covers STR-009
 */
final class DownloadEvent
{
    public const RESULT_GRANTED = 'granted';
    public const RESULT_DENIED = 'denied';
    public const RESULT_REDEEMED = 'redeemed';
    public const RESULT_EXPIRED = 'expired';
    public const RESULT_REVOKED = 'revoked';
    public const RESULT_ERROR = 'error';

    public function __construct(
        public readonly ?int $id,
        public readonly ?int $grantId,
        public readonly ?int $entitlementId,
        public readonly ?int $buyerId,
        public readonly ?int $assetVersionId,
        public readonly string $result,
        public readonly ?string $reason,
        public readonly ?string $correlationId,
        public readonly ?string $createdAt,
    ) {
        if (! in_array($result, [
            self::RESULT_GRANTED,
            self::RESULT_DENIED,
            self::RESULT_REDEEMED,
            self::RESULT_EXPIRED,
            self::RESULT_REVOKED,
            self::RESULT_ERROR,
        ], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown download event result "%s".', $result));
        }
    }

    /**
     * Named construction used by the application layer: the fields the
     * STR-009 minimum demands, with nulls where the fact is unknown
     * (e.g. entitlement_id on a no-entitlement denial).
     */
    public static function record(
        ?int $grantId,
        ?int $entitlementId,
        ?int $buyerId,
        ?int $assetVersionId,
        string $result,
        ?string $reason,
        ?string $correlationId,
    ): self {
        return new self(null, $grantId, $entitlementId, $buyerId, $assetVersionId, $result, $reason, $correlationId, null);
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
            grantId: isset($row['grant_id']) && $row['grant_id'] !== null ? (int) $row['grant_id'] : null,
            entitlementId: isset($row['entitlement_id']) && $row['entitlement_id'] !== null ? (int) $row['entitlement_id'] : null,
            buyerId: isset($row['buyer_id']) && $row['buyer_id'] !== null ? (int) $row['buyer_id'] : null,
            assetVersionId: isset($row['asset_version_id']) && $row['asset_version_id'] !== null ? (int) $row['asset_version_id'] : null,
            result: (string) ($row['result'] ?? self::RESULT_ERROR),
            reason: $row['reason'] ?? null,
            correlationId: $row['correlation_id'] ?? null,
            createdAt: $row['created_at'] ?? null,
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
            'grant_id'        => $this->grantId,
            'entitlement_id'  => $this->entitlementId,
            'buyer_id'        => $this->buyerId,
            'asset_version_id' => $this->assetVersionId,
            'result'          => $this->result,
            'reason'          => $this->reason,
            'correlation_id'  => $this->correlationId,
            'created_at'      => $this->createdAt,
        ];
    }

    /**
     * ViewModel-safe array (admin delivery stats surface; already
     * non-PII beyond the recorded risk metadata itself).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'grant_id'          => $this->grantId,
            'entitlement_id'    => $this->entitlementId,
            'buyer_id'          => $this->buyerId,
            'asset_version_id'  => $this->assetVersionId,
            'result'            => $this->result,
            'reason'            => $this->reason,
            'correlation_id'    => $this->correlationId,
            'created_at'        => $this->createdAt,
        ];
    }
}
