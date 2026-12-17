<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Asset upload completed event (PRD §8.4 event list; STR-002/STR-004).
 *
 * Fired when an upload session reaches `uploaded` and the version row
 * (with its server-generated quarantine-staging key) has been persisted.
 * The asset is NOT usable yet — inspection still has to run (STR-006);
 * consumers must treat this as "bytes received", not "file ready".
 *
 * Appended to the outbox INSIDE the same DB transaction as the state
 * change (invariant 15). Payload contract (schema v1):
 * ['asset_id' => int, 'asset_version_id' => int, 'product_id' => int|null].
 *
 * @covers STR-002 STR-004
 */
final class AssetUploaded extends DomainEvent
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
        return 'asset.uploaded';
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
