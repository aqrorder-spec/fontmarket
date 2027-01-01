<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Mode transition approved (MOM-05/06 — the maker-checker approval of the
 * SSOT §8.2 step 6): ready for execution.
 *
 * @covers MOM-05
 */
final class MarketplaceOperatingModeTransitionApproved extends DomainEvent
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
        return 'settings.marketplace_mode_transition_approved';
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
