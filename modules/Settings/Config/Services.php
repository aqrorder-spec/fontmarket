<?php

declare(strict_types=1);

namespace Modules\Settings\Config;

use Common\Contracts\CapabilityGuardInterface;
use Common\Contracts\CapabilityResolverInterface;
use Common\Contracts\MarketplaceNavigationInterface;
use Common\Contracts\OperatingModeProviderInterface;
use Modules\Settings\Application\Contracts\SettingStoreInterface;
use Modules\Settings\Application\Contracts\SettingsAdminQueryInterface;
use Modules\Settings\Application\Contracts\SettingsServiceInterface;
use Modules\Settings\Application\OperatingMode\GuardCapability;
use Modules\Settings\Application\OperatingMode\ProjectSellerNavigation;
use Modules\Settings\Application\OperatingMode\ProvideOperatingMode;
use Modules\Settings\Application\OperatingMode\PublishMarketplaceConfiguration;
use Modules\Settings\Application\OperatingMode\ResolveCapabilities;
use Modules\Settings\Application\Queries\SettingsAdminQuery;
use Modules\Settings\Application\SettingsService;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Modules\Settings\Infrastructure\Stores\ArraySettingStore;
use Modules\Settings\Infrastructure\Stores\VendorSettingStore;

/**
 * Settings module service registration (PRD §6.14 SET tail, §13.2; REA-MAP
 * §3 module 18), invoked once at pre_system by app/Config/Services::
 * registerModules() (same pattern as the Search/Identity modules).
 *
 * register() only registers lazy shared factories — there are NO event
 * subscriptions: NOTIFICATION templates and the ADMIN audit trail consume
 * nothing from this module (settings are read on demand).
 *
 * STORAGE SEAM (interface-first): the default 'settingStore' binding is
 * resolved GUARDED — VendorSettingStore (codeigniter4/settings package v2,
 * persistent) when the `setting()` helper exists, ArraySettingStore
 * (non-persistent, tests/sandbox only) otherwise. NO own settings table
 * migration: persistence lives in the vendor package table applied at the
 * owner `spark migrate --all` gate (PLAN §3 note 16).
 *
 * DOCUMENTED UPGRADE PATH (no edits made to the Delivery module here):
 * Delivery's DeliveryRules download TTL/limit constants MAY later read
 * settingsService() instead of consts — that change belongs to a future
 * Delivery task, never to this file.
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        // Guarded vendor seam (see class docblock): ArraySettingStore is the
        // sandbox/test fallback ONLY — non-persistent by design.
        self::factory(
            'settingStore',
            static fn (): SettingStoreInterface
                => function_exists('setting')
                    ? new VendorSettingStore()
                    : new ArraySettingStore(),
        );

        self::factory(
            'settingsService',
            static fn (): SettingsServiceInterface
                => new SettingsService(self::settingStore()),
        );

        self::factory(
            'settingsAdminQuery',
            static fn (): SettingsAdminQueryInterface
                => new SettingsAdminQuery(self::settingsService()),
        );

        // MOM-01..03 (the marketplace operating-mode control plane): the
        // repository, the resolver/guard/provider kernel implementations
        // and the publisher use case. Cross-module consumers reach these
        // through the KERNEL bindings (Config\Services::capabilityResolver/
        // capabilityGuard/operatingModeProvider) — never through this file
        // (ADR-0011/0012 contract placement).
        self::factory(
            'marketplaceConfigurationRepository',
            static fn (): MarketplaceConfigurationRepositoryInterface
                => new DatabaseMarketplaceConfigurationRepository(),
        );

        self::factory(
            'capabilityResolver',
            static fn (): CapabilityResolverInterface
                => new ResolveCapabilities(self::marketplaceConfigurationRepository()),
        );

        self::factory(
            'capabilityGuard',
            static fn (): CapabilityGuardInterface
                => new GuardCapability(service('capabilityResolver')),
        );

        self::factory(
            'operatingModeProvider',
            static fn (): OperatingModeProviderInterface
                => new ProvideOperatingMode(self::marketplaceConfigurationRepository()),
        );

        // MOM-04: the seller-surface navigation projection (consumed through
        // the kernel binding — the Identity account surface never imports
        // this module's internals).
        self::factory(
            'marketplaceNavigation',
            static fn (): MarketplaceNavigationInterface
                => new ProjectSellerNavigation(service('capabilityResolver')),
        );

        self::factory(
            'publishMarketplaceConfiguration',
            static fn (): PublishMarketplaceConfiguration
                => new PublishMarketplaceConfiguration(
                    self::marketplaceConfigurationRepository(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
        );
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; CI4 'services' alias resolves
    // service('settingStore') / service('settingsService') /
    // service('settingsAdminQuery') here)
    // ----------------------------------------------------------------

    public static function settingStore(bool $fresh = false): SettingStoreInterface
    {
        self::ensureRegistered();

        return self::resolve('settingStore', SettingStoreInterface::class, $fresh);
    }

    public static function settingsService(bool $fresh = false): SettingsServiceInterface
    {
        self::ensureRegistered();

        return self::resolve('settingsService', SettingsServiceInterface::class, $fresh);
    }

    /**
     * Admin settings-form read model (caller gates ADMIN_SETTINGS_MANAGE).
     */
    public static function settingsAdminQuery(bool $fresh = false): SettingsAdminQueryInterface
    {
        self::ensureRegistered();

        return self::resolve('settingsAdminQuery', SettingsAdminQueryInterface::class, $fresh);
    }

    public static function marketplaceConfigurationRepository(bool $fresh = false): MarketplaceConfigurationRepositoryInterface
    {
        self::ensureRegistered();

        return self::resolve('marketplaceConfigurationRepository', MarketplaceConfigurationRepositoryInterface::class, $fresh);
    }

    public static function capabilityResolver(bool $fresh = false): CapabilityResolverInterface
    {
        self::ensureRegistered();

        return self::resolve('capabilityResolver', CapabilityResolverInterface::class, $fresh);
    }

    public static function capabilityGuard(bool $fresh = false): CapabilityGuardInterface
    {
        self::ensureRegistered();

        return self::resolve('capabilityGuard', CapabilityGuardInterface::class, $fresh);
    }

    public static function operatingModeProvider(bool $fresh = false): OperatingModeProviderInterface
    {
        self::ensureRegistered();

        return self::resolve('operatingModeProvider', OperatingModeProviderInterface::class, $fresh);
    }

    public static function marketplaceNavigation(bool $fresh = false): MarketplaceNavigationInterface
    {
        self::ensureRegistered();

        return self::resolve('marketplaceNavigation', MarketplaceNavigationInterface::class, $fresh);
    }

    /**
     * Publish the next marketplace configuration version (caller gates
     * ADMIN_SETTINGS_MANAGE inside the use case).
     */
    public static function publishMarketplaceConfiguration(bool $fresh = false): PublishMarketplaceConfiguration
    {
        self::ensureRegistered();

        return self::resolve('publishMarketplaceConfiguration', PublishMarketplaceConfiguration::class, $fresh);
    }

    // ----------------------------------------------------------------

    private static function factory(string $name, \Closure $make): void
    {
        self::$factories[$name] = $make;
    }

    /**
     * Late-boot guard: static accessors may be hit before pre_system in
     * edge paths (tests) — register() is idempotent.
     */
    private static function ensureRegistered(): void
    {
        if (self::$factories === []) {
            self::register();
        }
    }

    private static function resolve(string $name, string $expected, bool $fresh): object
    {
        if ($fresh) {
            unset(self::$shared[$name]);
        }

        if (! isset(self::$shared[$name])) {
            $make = self::$factories[$name] ?? null;

            if ($make === null) {
                throw new \RuntimeException(sprintf('Service "%s" is not registered.', $name));
            }

            self::$shared[$name] = $make();
        }

        $service = self::$shared[$name];

        if (! $service instanceof $expected) {
            throw new \RuntimeException(sprintf('Service "%s" does not implement %s.', $name, $expected));
        }

        return $service;
    }
}
