<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Entities;

use Modules\Order\Domain\Enums\OrderStatus;

/**
 * One order_status_histories row: the append-only transition trace of the
 * order state machine (PRD §6.6; invariant 12 — every transition is
 * recorded with from/to, optional actor/reason and the provider reference
 * context for markPaid; no secrets ever).
 *
 * History rows are immutable: created_at only, no updated_at, no soft
 * deletes (records preserved, PRD §10.6). The initial placement row is
 * recorded with from_status = NULL, to_status = pending_payment.
 *
 * @covers PAY-001 CHK-003
 */
final class OrderStatusHistory
{
    /**
     * @param string|null $fromStatus       previous status (NULL for the initial placement row)
     * @param string      $toStatus         target status (OrderStatus value)
     * @param int|null    $actorId          acting user id (NULL for scheduler/provider-driven moves)
     * @param string|null $reason           human-readable transition reason (no secrets)
     * @param string|null $providerReference provider transaction reference (markPaid context only)
     */
    private function __construct(
        public readonly ?int $id,
        public readonly int $orderId,
        public readonly ?string $fromStatus,
        public readonly string $toStatus,
        public readonly ?int $actorId,
        public readonly ?string $reason,
        public readonly ?string $providerReference,
        public readonly ?string $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            orderId: (int) ($row['order_id'] ?? 0),
            fromStatus: isset($row['from_status']) && $row['from_status'] !== null ? (string) $row['from_status'] : null,
            toStatus: (string) ($row['to_status'] ?? ''),
            actorId: isset($row['actor_id']) && $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
            reason: isset($row['reason']) && $row['reason'] !== null ? (string) $row['reason'] : null,
            providerReference: isset($row['provider_reference']) && $row['provider_reference'] !== null
                ? (string) $row['provider_reference']
                : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
        );
    }

    /**
     * Initial placement row: from = NULL, to = pending_payment, the buyer
     * as actor (the placement IS the buyer's act).
     */
    public static function placement(int $orderId, int $buyerId): self
    {
        return new self(null, $orderId, null, OrderStatus::PENDING_PAYMENT->value, $buyerId, null, null, null);
    }

    /**
     * Transition row: from/to pair plus optional actor, reason and
     * provider reference context.
     */
    public static function transition(
        int $orderId,
        ?string $fromStatus,
        string $toStatus,
        ?int $actorId = null,
        ?string $reason = null,
        ?string $providerReference = null,
    ): self {
        return new self(null, $orderId, $fromStatus, $toStatus, $actorId, $reason, $providerReference, null);
    }

    /**
     * Insert payload (explicit columns; created_at is written by the
     * repository from the Clock).
     *
     * @return array<string, string|int|null>
     */
    public function toInsertRow(): array
    {
        return [
            'order_id'           => $this->orderId,
            'from_status'        => $this->fromStatus,
            'to_status'          => $this->toStatus,
            'actor_id'           => $this->actorId,
            'reason'             => $this->reason,
            'provider_reference' => $this->providerReference,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'order_id'           => $this->orderId,
            'from_status'        => $this->fromStatus,
            'to_status'          => $this->toStatus,
            'actor_id'           => $this->actorId,
            'reason'             => $this->reason,
            'provider_reference' => $this->providerReference,
            'created_at'         => $this->createdAt,
        ];
    }
}
