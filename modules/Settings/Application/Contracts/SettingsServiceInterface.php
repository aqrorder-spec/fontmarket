<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Contracts;

/**
 * Typed runtime-settings access + audited updates (PRD §13.2, REA-MAP §3
 * module 18). Callers NEVER touch raw storage; every value crosses as its
 * declared catalog type.
 */
interface SettingsServiceInterface
{
    /** Marketplace.siteName (string, default 'FontMarket' TBD DEC-001). */
    public function siteName(): string;

    /** Marketplace.platformFeePercent as float; null = fee off (TBD DEC-010). */
    public function platformFeePercent(): ?float;

    /** Marketplace.downloadAttemptLimit (int >= 0; 0 = uncapped TBD). */
    public function downloadAttemptLimit(): int;

    /** Marketplace.downloadUrlTtlSeconds (int 30..3600, default 300 TBD). */
    public function downloadUrlTtlSeconds(): int;

    /** Marketplace.activePaymentProviders (list of provider ids, default ['fake'] TBD DEC-006). */
    public function activePaymentProviders(): array;

    /** Marketplace.maintenanceMode (bool, default false TBD). */
    public function maintenanceMode(): bool;

    /** Marketplace.defaultCurrency (ISO-4217 allow-list, default 'USD' TBD DEC-008). */
    public function defaultCurrency(): string;

    /**
     * Validate + persist one catalog key, then AUDIT the change (actor,
     * old/new safe values, reason; timestamp comes from the audit row —
     * PRD §13.2 last bullet).
     *
     * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the update owns its permission
     * gate — ADMIN_SETTINGS_MANAGE from the actor context (a bare actorId
     * carried no groups).
     *
     * @throws \Common\Authorization\AuthorizationDeniedException actor lacks ADMIN_SETTINGS_MANAGE
     * @throws \Modules\Settings\Domain\Exceptions\SettingKeyNotFound  unknown key
     * @throws \Modules\Settings\Domain\Exceptions\InvalidSettingValue   value fails catalog rules
     */
    public function update(\Common\Authorization\ActorContext $actor, string $key, mixed $value, string $reason): void;

    /** Typed current value for one catalog key (admin query use). */
    public function typedCurrent(string $key): mixed;
}
