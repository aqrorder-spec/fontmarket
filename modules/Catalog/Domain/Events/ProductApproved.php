<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Product approved event (PRD §8.4; CAT-007).
 *
 * Emitted by the DecideProduct use case when moderation approves a
 * submission. Appended to the outbox inside the SAME database transaction
 * as the decision (invariant 15). Payload contract (schema v1):
 * ['product_id' => int, 'creator_id' => int, 'version' => int].
 *
 * Cross-module consumers (future modules): Search indexing eligibility,
 * Analytics (moderation.product_approved funnel), Notification (creator
 * notice). Catalog itself never touches those modules (PRD §8.3).
 *
 * @covers CAT-007
 */
final class ProductApproved extends DomainEvent
{
    public function __construct(
        private readonly int $productId,
        private readonly int $creatorId,
        private readonly int $version,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'catalog.product_approved';
    }

    public function aggregateId(): int
    {
        return $this->productId;
    }

    /**
     * @return array{product_id: int, creator_id: int, version: int}
     */
    public function payload(): array
    {
        return [
            'product_id' => $this->productId,
            'creator_id' => $this->creatorId,
            'version'    => $this->version,
        ];
    }
}
