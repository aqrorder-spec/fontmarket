<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Product archived event (PM-RIDER-03, PM-AUD-03 PM3-CAT-03; CAT-007).
 *
 * Emitted by the ArchiveProduct use case (published → archived — the
 * terminal retirement; the product leaves the public catalog
 * permanently). Appended to the outbox inside the SAME database
 * transaction as the status update (invariant 15). Payload contract
 * (schema v1): ['product_id' => int, 'creator_id' => int, 'version' =>
 * int, 'archived_at' => string|null].
 *
 * CROSS-MODULE CONTRACT (binding, per REA-MAP §3/§4.4): a future indexed
 * Search engine (DEC-018) subscribes to 'catalog.product_archived' as
 * its terminal un-publish trigger (no later transition can re-publish the
 * same id); Analytics subscribes for catalog-shrink metrics; the
 * Notification module (outbox owner) relays creator notices. The archival
 * note text stays in the product_versions history row and the audit log,
 * never in the payload.
 *
 * @covers CAT-007
 */
final class ProductArchived extends DomainEvent
{
    public function __construct(
        private readonly int $productId,
        private readonly int $creatorId,
        private readonly int $version,
        private readonly ?string $archivedAt,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'catalog.product_archived';
    }

    public function aggregateId(): int
    {
        return $this->productId;
    }

    /**
     * @return array{product_id: int, creator_id: int, version: int, archived_at: string|null}
     */
    public function payload(): array
    {
        return [
            'product_id'  => $this->productId,
            'creator_id'  => $this->creatorId,
            'version'     => $this->version,
            'archived_at' => $this->archivedAt,
        ];
    }
}
