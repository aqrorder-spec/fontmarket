<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Product rejected event (PRD §8.4; CAT-007; §6.12 minimum analytics
 * name moderation.product_rejected — reachable via AnalyticsRules::NAME_MAP).
 *
 * Emitted by the DecideProduct use case when moderation rejects a
 * submission. Appended to the outbox inside the SAME database transaction
 * as the decision (invariant 15). Payload contract (schema v1):
 * ['product_id' => int, 'creator_id' => int, 'version' => int, 'reason'
 * => string|null]. The moderator's free-text reason is part of the fact;
 * Analytics scrubs nothing here because the reason is already
 * pseudonymous moderation context (no PII discipline violation — PRD
 * §6.12 forbids PII in payloads, and moderators enter decision notes,
 * not personal data).
 *
 * Cross-module consumers (future modules): Analytics (funnel), Notification
 * (creator notice). Catalog itself never touches those modules (PRD §8.3).
 *
 * @covers CAT-007
 */
final class ProductRejected extends DomainEvent
{
    public function __construct(
        private readonly int $productId,
        private readonly int $creatorId,
        private readonly int $version,
        private readonly ?string $reason = null,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'catalog.product_rejected';
    }

    public function aggregateId(): int
    {
        return $this->productId;
    }

    /**
     * @return array{product_id: int, creator_id: int, version: int, reason: string|null}
     */
    public function payload(): array
    {
        return [
            'product_id' => $this->productId,
            'creator_id' => $this->creatorId,
            'version'    => $this->version,
            'reason'     => $this->reason,
        ];
    }
}
