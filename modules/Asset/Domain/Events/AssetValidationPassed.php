<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Asset validation passed event (PRD §8.4 event list; STR-004/STR-006/STR-007).
 *
 * Fired when a version passes BOTH gates — inspection (scanner verdict
 * passed, `scanning -> validated`) and the integrity/metadata check — and
 * is promoted to `ready` with its final immutable object key. Consumers may
 * treat the version as usable/publishable material (product attachment is
 * a separate, explicit action).
 *
 * Appended to the outbox INSIDE the same DB transaction as the promotion
 * (invariant 15). Payload contract (schema v1):
 * ['asset_id' => int, 'asset_version_id' => int, 'product_id' => int|null].
 *
 * @covers STR-004 STR-006 STR-007
 */
final class AssetValidationPassed extends DomainEvent
{
    public function __construct(
        private readonly int $assetId,
        private readonly int $assetVersionId,
        private readonly ?int $productId,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'asset.validation_passed';
    }

    public function aggregateId(): int
    {
        return $this->assetId;
    }

    /**
     * @return array{asset_id: int, asset_version_id: int, product_id: int|null}
     */
    public function payload(): array
    {
        return [
            'asset_id'        => $this->assetId,
            'asset_version_id' => $this->assetVersionId,
            'product_id'      => $this->productId,
        ];
    }
}
