<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Events;

use Common\Events\DomainEvent;

/**
 * A creator (or ops on their behalf) requested a payout (FIN-004).
 * Emitted by RequestPayout inside the same DB transaction as the
 * payout_requests insert (transactional outbox, invariant 15) and published
 * post-commit.
 *
 * Event-name/payload contract (Notification module reconciliation point):
 *   name:    'finance.payout_requested'
 *   payload: payout_ref (string), creator_id (int), amount_minor (int),
 *            currency (string)
 *
 * @covers FIN-004
 */
final class PayoutRequested extends DomainEvent
{
    public const EVENT_NAME = 'finance.payout_requested';

    public function __construct(
        public readonly string $payoutRef,
        public readonly int $creatorId,
        public readonly int $amountMinor,
        public readonly string $currency,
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
        ];
    }
}
