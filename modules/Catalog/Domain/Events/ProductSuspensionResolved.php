<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Product suspension-resolved event (PM-RIDER-03, PM-AUD-03 PM3-CAT-03;
 * CAT-007).
 *
 * Emitted by the ResolveSuspension use case (suspended → under_review |
 * published). Appended to the outbox inside the SAME database transaction
 * as the status update (invariant 15). Payload contract (schema v1):
 * ['product_id' => int, 'creator_id' => int, 'version' => int, 'to' =>
 * string].
 *
 * CROSS-MODULE CONTRACT (binding, per REA-MAP §3/§4.4): a future indexed
 * Search engine (DEC-018) subscribes to 'catalog.product_suspension_
 * resolved' for its re-publish trigger (the 'to' field discriminates the
 * under_review from the published target); Analytics subscribes for
 * funnel metrics; the Notification module (outbox owner) relays creator
 * notices. The resolution reason text stays in the product_versions
 * history row and the audit log, never in the payload.
 *
 * @covers CAT-007
 */
final class ProductSuspensionResolved extends DomainEvent
{
    /**
     * @param ProductStatusValue::UNDER_REVIEW|ProductStatusValue::PUBLISHED $to
     */
    public function __construct(
        private readonly int $productId,
        private readonly int $creatorId,
        private readonly int $version,
        private readonly string $to,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'catalog.product_suspension_resolved';
    }

    public function aggregateId(): int
    {
        return $this->productId;
    }

    /**
     * @return array{product_id: int, creator_id: int, version: int, to: string}
     */
    public function payload(): array
    {
        return [
            'product_id' => $this->productId,
            'creator_id' => $this->creatorId,
            'version'    => $this->version,
            'to'         => $this->to,
        ];
    }
}
