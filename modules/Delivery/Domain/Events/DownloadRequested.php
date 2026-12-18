<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Events;

use Common\Events\DomainEvent;

/**
 * Download request outcome event (STR-008/STR-009; PRD §8.4 committed
 * fact): one download request reached the delivery module and produced a
 * result — granted or denied-with-reason. Emitted on the granted path
 * (denials are recorded as download_events rows and surface as the
 * exception; the outbox event carries the successful request outcome for
 * Notification/analytics consumers).
 *
 * Aggregate: the requesting buyer (the requester is the aggregate of a
 * request event; the entitlement id rides the payload).
 *
 * @covers STR-008 STR-009
 */
final class DownloadRequested extends DomainEvent
{
    public function __construct(
        private readonly int $buyerId,
        private readonly ?int $entitlementId,
        private readonly ?int $assetVersionId,
        private readonly string $result,
        private readonly ?string $reason,
        ?\DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'delivery.download_requested';
    }

    public function aggregateId(): int|string
    {
        return $this->buyerId;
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
            'entitlement_id'   => $this->entitlementId,
            'buyer_id'          => $this->buyerId,
            'asset_version_id'  => $this->assetVersionId,
            'result'            => $this->result,
            'reason'            => $this->reason,
        ];
    }
}
