<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Product suspended event (PM-RIDER-03, PM-AUD-03 PM3-CAT-03; CAT-007).
 *
 * Emitted by the SuspendProduct use case when a published product leaves
 * the public catalog (published → suspended). Appended to the outbox
 * inside the SAME database transaction as the status update (invariant
 * 15). Payload contract (schema v1): ['product_id' => int,
 * 'creator_id' => int, 'version' => int, 'reason_present' => true].
 *
 * CROSS-MODULE CONTRACT (binding, per REA-MAP §3/§4.4): a future indexed
 * Search engine (DEC-018) subscribes to 'catalog.product_suspended' as
 * its un-publish trigger; Analytics subscribes for funnel metrics; the
 * Notification module (outbox owner) relays creator notices. The event
 * carries reason_present only — the suspension reason text stays in the
 * product_versions history row and the audit log, never in the payload
 * (the moderator's note is not broadcast data).
 *
 * @covers CAT-007
 */
final class ProductSuspended extends DomainEvent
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
        return 'catalog.product_suspended';
    }

    public function aggregateId(): int
    {
        return $this->productId;
    }

    /**
     * @return array{product_id: int, creator_id: int, version: int, reason_present: bool}
     */
    public function payload(): array
    {
        return [
            'product_id'     => $this->productId,
            'creator_id'     => $this->creatorId,
            'version'        => $this->version,
            'reason_present' => true,
        ];
    }
}
