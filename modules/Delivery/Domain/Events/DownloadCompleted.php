<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Events;

use Common\Events\DomainEvent;

/**
 * Download completion event (STR-008/STR-009; PRD §8.4 committed fact): a
 * temporary access was issued and recorded — grant ref + entitlement +
 * asset version + delivery posture. Follows DownloadRequested on the
 * granted path inside the same application use case.
 *
 * Aggregate: the grant (public grant_ref as the aggregate identifier).
 *
 * @covers STR-008 STR-009
 */
final class DownloadCompleted extends DomainEvent
{
    public function __construct(
        private readonly string $grantRef,
        private readonly int $entitlementId,
        private readonly int $buyerId,
        private readonly int $assetVersionId,
        private readonly string $deliveryMode,
        ?\DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'delivery.download_completed';
    }

    public function aggregateId(): int|string
    {
        return $this->grantRef;
    }

    /**
     * No presigned URL, no object key — payload stays non-secret (PRD
     * §6.12; the URL is a bearer credential and never leaves the module).
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'grant_ref'        => $this->grantRef,
            'entitlement_id'   => $this->entitlementId,
            'buyer_id'         => $this->buyerId,
            'asset_version_id' => $this->assetVersionId,
            'delivery_mode'    => $this->deliveryMode,
        ];
    }
}
