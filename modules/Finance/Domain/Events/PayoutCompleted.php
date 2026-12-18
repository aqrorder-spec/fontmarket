<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Events;

use Common\Events\DomainEvent;

/**
 * A payout was processed: the request reached 'processed', a provider
 * transfer row was written and the payout ledger transaction appended
 * (FIN-005). Emitted by ProcessPayout inside the same DB transaction as
 * the state change (transactional outbox, invariant 15).
 *
 * Event-name/payload contract (Notification module reconciliation point):
 *   name:    'finance.payout_completed'
 *   payload: payout_ref (string), creator_id (int), amount_minor (int),
 *            currency (string), provider_ref (string|null)
 *
 * @covers FIN-005
 */
final class PayoutCompleted extends DomainEvent
{
    public const EVENT_NAME = 'finance.payout_completed';

    public function __construct(
        public readonly string $payoutRef,
        public readonly int $creatorId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly ?string $providerRef,
        ?\DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return self::EVENT_NAME;
    }

    public function aggregateId(): int|string
    {
        return $this->payoutRef;
    }

    public function payload(): array
    {
        return [
            'payout_ref'   => $this->payoutRef,
            'creator_id'   => $this->creatorId,
            'amount_minor' => $this->amountMinor,
            'currency'     => $this->currency,
            'provider_ref' => $this->providerRef,
        ];
    }
}
