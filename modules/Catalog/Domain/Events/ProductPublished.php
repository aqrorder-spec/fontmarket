<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Product published event (PRD §8.4; CAT-007).
 *
 * Emitted by the PublishProduct use case when an approved product becomes
 * publicly visible. Appended to the outbox inside the SAME database
 * transaction as the status update (invariant 15). Payload contract
 * (schema v1): ['product_id' => int, 'creator_id' => int, 'version' => int].
 *
 * CROSS-MODULE CONTRACT (binding, per REA-MAP §3/§4.4): the future Search
 * module subscribes to 'catalog.product_published' to add the product to
 * its published-only index; Analytics subscribes for funnel metrics; the
 * Notification module (outbox owner) relays creator notices. Catalog never
 * writes into another module's tables (PRD §8.3).
 *
 * @covers CAT-007
 */
final class ProductPublished extends DomainEvent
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
        return 'catalog.product_published';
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
