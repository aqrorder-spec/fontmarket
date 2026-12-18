<?php

declare(strict_types=1);

namespace Modules\License\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Entitlement granted event (LIC-003; REA-MAP §6 domain events: EntitlementGranted).
 *
 * Appended to the outbox INSIDE the issuance transaction (invariant 15) and
 * published post-commit; downstream (Notification emails, Analytics) never
 * sees a grant that rolled back.
 *
 * Payload contract (schema v1):
 *   ['entitlement_id' => int, 'order_id' => int, 'buyer_id' => int, 'product_id' => int]
 *
 * @covers LIC-003
 */
final class LicenseEntitlementGranted extends DomainEvent
{
    public function __construct(
        private readonly int $entitlementId,
        private readonly int $orderId,
        private readonly int $buyerId,
        private readonly int $productId,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'license.entitlement_granted';
    }

    public function aggregateId(): int
    {
        return $this->entitlementId;
    }

    /**
     * @return array{entitlement_id: int, order_id: int, buyer_id: int, product_id: int}
     */
    public function payload(): array
    {
        return [
            'entitlement_id' => $this->entitlementId,
            'order_id'       => $this->orderId,
            'buyer_id'       => $this->buyerId,
            'product_id'    => $this->productId,
        ];
    }
}
