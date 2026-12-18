<?php

declare(strict_types=1);

namespace Modules\License\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Entitlement status changed event (LIC-005; PRD §8.4).
 *
 * Appended to the outbox inside the same transaction as the status update
 * (invariant 15). The from/to/reason payload is the transition trail — the
 * append-only audit_logs row carries the same facts for admins; nothing is
 * ever deleted or rewritten (LIC-005: history preserved).
 *
 * Payload contract (schema v1):
 *   ['entitlement_id' => int, 'from' => string, 'to' => string, 'reason' => string|null]
 *
 * @covers LIC-005
 */
final class EntitlementStatusChanged extends DomainEvent
{
    public function __construct(
        private readonly int $entitlementId,
        private readonly string $from,
        private readonly string $to,
        private readonly ?string $reason,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'license.entitlement_status_changed';
    }

    public function aggregateId(): int
    {
        return $this->entitlementId;
    }

    /**
     * @return array{entitlement_id: int, from: string, to: string, reason: string|null}
     */
    public function payload(): array
    {
        return [
            'entitlement_id' => $this->entitlementId,
            'from'          => $this->from,
            'to'            => $this->to,
            'reason'        => $this->reason,
        ];
    }
}
