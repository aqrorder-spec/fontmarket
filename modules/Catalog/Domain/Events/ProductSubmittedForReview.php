<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Product submitted for review event (PRD §8.4; CAT-007).
 *
 * Appended to the outbox inside the SAME database transaction as the
 * product status update (invariant 15). Payload contract (schema v1):
 * ['product_id' => int, 'creator_id' => int, 'version' => int].
 *
 * The version is the NEW product version recorded with the submission
 * snapshot (CAT-008 traceability for consumers).
 *
 * @covers CAT-007
 */
final class ProductSubmittedForReview extends DomainEvent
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
        return 'catalog.product_submitted_for_review';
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
