<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * The operating mode CHANGED (MOM-05/06 — the SSOT §8.2 step 10/§10 event
 * set): the new immutable version + the mode + the active pointer landed
 * atomically. Consumers (MOM-07) invalidate caches on this event.
 *
 * @covers MOM-05 MOM-06
 */
final class MarketplaceOperatingModeChanged extends DomainEvent
{
    public function __construct(
        private readonly int $marketplaceSettingId,
        private readonly int $transitionId,
        private readonly string $fromMode,
        private readonly string $toMode,
        private readonly int $version,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'settings.marketplace_operating_mode_changed';
    }

    public function aggregateId(): int
    {
        return $this->marketplaceSettingId;
    }

    /**
     * @return array{marketplace_setting_id: int, transition_id: int, from_mode: string, to_mode: string, version: int}
     */
    public function payload(): array
    {
        return [
            'marketplace_setting_id' => $this->marketplaceSettingId,
            'transition_id'          => $this->transitionId,
            'from_mode'              => $this->fromMode,
            'to_mode'                => $this->toMode,
            'version'                => $this->version,
        ];
    }
}
