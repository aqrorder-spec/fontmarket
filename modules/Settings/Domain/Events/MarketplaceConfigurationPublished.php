<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Marketplace configuration published event (MOM-03, SSOT §8 publication
 * invariant: the version row, the active-pointer swap, the audit record
 * and this event share ONE transaction).
 *
 * Payload contract (schema v1):
 * ['marketplace_setting_id' => int, 'version' => int, 'operating_mode' => string].
 *
 * @covers MOM-03
 */
final class MarketplaceConfigurationPublished extends DomainEvent
{
    public function __construct(
        private readonly int $marketplaceSettingId,
        private readonly int $version,
        private readonly string $operatingMode,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'settings.marketplace_configuration_published';
    }

    public function aggregateId(): int
    {
        return $this->marketplaceSettingId;
    }

    /**
     * @return array{marketplace_setting_id: int, version: int, operating_mode: string}
     */
    public function payload(): array
    {
        return [
            'marketplace_setting_id' => $this->marketplaceSettingId,
            'version'                => $this->version,
            'operating_mode'         => $this->operatingMode,
        ];
    }
}
