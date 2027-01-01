<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * FX snapshot recorded event (D06-BUILD-01; LOC-001, DEC-022).
 *
 * Emitted by RecordFxRateSnapshot inside the SAME AtomicTransaction as
 * the append (invariant 15). Payload contract (schema v1): ids + the
 * scaled rate only — the exact integer carries the full precision (a
 * formatted decimal would be display, not fact). The future consumers
 * the discovery report projected (checkout rate-lock at IDR activation)
 * subscribe to 'localization.fx_rate_snapshot_recorded'.
 *
 * CROSS-MODULE CONTRACT (binding, per REA-MAP §3/§4.4): Localization
 * only EMITS in this slice — no subscriber exists yet; the outbox owner
 * (Notification) drains it like any other row.
 */
final class FxRateSnapshotRecorded extends DomainEvent
{
    public function __construct(
        private readonly int $snapshotId,
        private readonly string $source,
        private readonly string $baseCurrency,
        private readonly string $quoteCurrency,
        private readonly int $rateScaled,
        private readonly string $validFrom,
        private readonly ?string $validUntil,
        private readonly int $recordedBy,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'localization.fx_rate_snapshot_recorded';
    }

    public function aggregateId(): int
    {
        return $this->snapshotId;
    }

    /**
     * @return array{snapshot_id: int, source: string, base_currency: string, quote_currency: string, rate_scaled: int, valid_from: string, valid_until: string|null, recorded_by: int}
     */
    public function payload(): array
    {
        return [
            'snapshot_id'    => $this->snapshotId,
            'source'         => $this->source,
            'base_currency'  => $this->baseCurrency,
            'quote_currency' => $this->quoteCurrency,
            'rate_scaled'    => $this->rateScaled,
            'valid_from'     => $this->validFrom,
            'valid_until'    => $this->validUntil,
            'recorded_by'    => $this->recordedBy,
        ];
    }
}
