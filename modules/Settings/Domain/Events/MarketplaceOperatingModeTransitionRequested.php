<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Mode transition requested (MOM-05/06 — the SSOT §8.2 step 4/§10 event
 * set): the request + preflight persisted, awaiting approval (or
 * blocked). Payload carries ids/modes — never secrets.
 *
 * @covers MOM-05
 */
final class MarketplaceOperatingModeTransitionRequested extends DomainEvent
{
    public function __construct(
        private readonly int $marketplaceSettingId,
        private readonly int $transitionId,
        private readonly string $fromMode,
        private readonly string $toMode,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'settings.marketplace_mode_transition_requested';
    }

    public function aggregateId(): int
    {
        return $this->marketplaceSettingId;
    }

    /**
     * @return array{marketplace_setting_id: int, transition_id: int, from_mode: string, to_mode: string}
     */
    public function payload(): array
    {
        return [
            'marketplace_setting_id' => $this->marketplaceSettingId,
            'transition_id'          => $this->transitionId,
            'from_mode'              => $this->fromMode,
            'to_mode'                => $this->toMode,
        ];
    }
}
