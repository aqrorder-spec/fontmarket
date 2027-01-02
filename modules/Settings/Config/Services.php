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
use Modules\Settings\Application\OperatingMode\ApproveModeTransition;
use Modules\Settings\Application\OperatingMode\CancelModeTransition;
use Modules\Settings\Application\OperatingMode\ExecuteModeTransition;
use Modules\Settings\Application\OperatingMode\GuardCapability;
use Modules\Settings\Application\OperatingMode\InvalidateMarketplaceCache;
use Modules\Settings\Application\OperatingMode\ProjectSellerNavigation;
use Modules\Settings\Application\OperatingMode\ProvideOperatingMode;
use Modules\Settings\Application\OperatingMode\PublishMarketplaceConfiguration;
use Modules\Settings\Application\OperatingMode\OperatingModeAdminQuery;
use Modules\Settings\Application\OperatingMode\RequestModeTransition;
use Modules\Settings\Application\OperatingMode\ResolveCapabilities;
use Modules\Settings\Application\Queries\SettingsAdminQuery;
use Modules\Settings\Application\SettingsService;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\Contracts\ModeTransitionPreflightInterface;
use Modules\Settings\Domain\Contracts\ModeTransitionRepositoryInterface;
use Modules\Settings\Infrastructure\Marketplace\CachedMarketplaceConfigurationRepository;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Modules\Settings\Infrastructure\Marketplace\DatabaseModeTransitionPreflight;
use Modules\Settings\Infrastructure\Marketplace\DatabaseModeTransitionRepository;
use Modules\Settings\Infrastructure\Stores\ArraySettingStore;
use Modules\Settings\Infrastructure\Stores\VendorSettingStore;

/**
 * Settings module service registration (PRD §6.14 SET tail, §13.2; REA-MAP
 * §3 module 18), invoked once at pre_system by app/Config/Services::
 * registerModules() (same pattern as the Search/Identity modules).
 *
 * register() registers lazy shared factories PLUS — since MOM-07 — the
 * module's OWN cache-invalidation subscriptions on the two marketplace
 * configuration events (settings.marketplace_operating_mode_changed /
 * settings.marketplace_configuration_published: the outbox consumer that
 * re-bumps the marketplace cache generation). NOTIFICATION templates and
 * the ADMIN audit trail still consume nothing from this module (settings
 * are read on demand).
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

        // MOM-07: the HOT read seams (resolver + provider, and through
        // them the navigation projection) bind the CACHED repository —
        // one configuration read per cache generation; the critical paths
        // (publisher, the transition machine) keep the uncached binding.
        self::factory(
            'capabilityResolver',
            static fn (): CapabilityResolverInterface
                => new ResolveCapabilities(new CachedMarketplaceConfigurationRepository(
                    new DatabaseMarketplaceConfigurationRepository(),
                )),
        );

        self::factory(
            'capabilityGuard',
            static fn (): CapabilityGuardInterface
                => new GuardCapability(service('capabilityResolver')),
        );

        self::factory(
            'operatingModeProvider',
            static fn (): OperatingModeProviderInterface
                => new ProvideOperatingMode(new CachedMarketplaceConfigurationRepository(
                    new DatabaseMarketplaceConfigurationRepository(),
                )),
        );

        // MOM-04: the seller-surface navigation projection (consumed through
        // the kernel binding — the Identity account surface never imports
        // this module's internals).
        self::factory(
            'marketplaceNavigation',
            static fn (): MarketplaceNavigationInterface
                => new ProjectSellerNavigation(service('capabilityResolver')),
        );

        // MOM-05/06: the mode-transition state machine — the repository,
        // the preflight, and the four use cases (request / approve /
        // cancel / execute). Consumed through this module's registry;
        // cross-module consumers would resolve a kernel seam (MOM-07+).
        self::factory(
            'modeTransitionRepository',
            static fn (): ModeTransitionRepositoryInterface
                => new DatabaseModeTransitionRepository(),
        );

        self::factory(
            'operatingModeAdminQuery',
            static fn (): OperatingModeAdminQuery
                => new OperatingModeAdminQuery(
                    self::marketplaceConfigurationRepository(),
                    self::modeTransitionRepository(),
                ),
        );

        self::factory(
            'modeTransitionPreflight',
            static fn (): ModeTransitionPreflightInterface
                => new DatabaseModeTransitionPreflight(),
        );

        self::factory(
            'requestModeTransition',
            static fn (): RequestModeTransition
                => new RequestModeTransition(
                    self::marketplaceConfigurationRepository(),
                    self::modeTransitionRepository(),
                    self::modeTransitionPreflight(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
        );

        self::factory(
            'approveModeTransition',
            static fn (): ApproveModeTransition
                => new ApproveModeTransition(
                    self::modeTransitionRepository(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
        );

        self::factory(
            'cancelModeTransition',
            static fn (): CancelModeTransition
                => new CancelModeTransition(
                    self::modeTransitionRepository(),
                    service('auditWriter'),
                    service('clock'),
                ),
        );

        self::factory(
            'executeModeTransition',
            static fn (): ExecuteModeTransition
                => new ExecuteModeTransition(
                    self::marketplaceConfigurationRepository(),
                    self::modeTransitionRepository(),
                    self::modeTransitionPreflight(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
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

        // MOM-07 (§10): the module's OWN cache-invalidation consumer on
        // the two marketplace configuration events — the explicit
        // per-event-name subscription pattern (the Notification module's
        // contract: the coupling stays visible, no wildcards). The
        // OutboxProcessor replays the outbox rows under their original
        // event names, so this consumer fires post-commit on every
        // publication and every completed mode change.
        $cacheInvalidator = new InvalidateMarketplaceCache();

        service('eventDispatcher')->subscribe(
            'settings.marketplace_operating_mode_changed',
            $cacheInvalidator,
        );

        service('eventDispatcher')->subscribe(
            'settings.marketplace_configuration_published',
            $cacheInvalidator,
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

    public static function modeTransitionRepository(bool $fresh = false): ModeTransitionRepositoryInterface
    {
        self::ensureRegistered();

        return self::resolve('modeTransitionRepository', ModeTransitionRepositoryInterface::class, $fresh);
    }

    public static function modeTransitionPreflight(bool $fresh = false): ModeTransitionPreflightInterface
    {
        self::ensureRegistered();

        return self::resolve('modeTransitionPreflight', ModeTransitionPreflightInterface::class, $fresh);
    }

    /**
     * The admin read seam (D28-MOM-SURFACE-01): the /admin/settings/mode
     * page's overview — NOT cached (the curation-surface posture).
     */
    public static function operatingModeAdminQuery(bool $fresh = false): OperatingModeAdminQuery
    {
        self::ensureRegistered();

        return self::resolve('operatingModeAdminQuery', OperatingModeAdminQuery::class, $fresh);
    }

    public static function requestModeTransition(bool $fresh = false): RequestModeTransition
    {
        self::ensureRegistered();

        return self::resolve('requestModeTransition', RequestModeTransition::class, $fresh);
    }

    public static function approveModeTransition(bool $fresh = false): ApproveModeTransition
    {
        self::ensureRegistered();

        return self::resolve('approveModeTransition', ApproveModeTransition::class, $fresh);
    }

    public static function cancelModeTransition(bool $fresh = false): CancelModeTransition
    {
        self::ensureRegistered();

        return self::resolve('cancelModeTransition', CancelModeTransition::class, $fresh);
    }

    public static function executeModeTransition(bool $fresh = false): ExecuteModeTransition
    {
        self::ensureRegistered();

        return self::resolve('executeModeTransition', ExecuteModeTransition::class, $fresh);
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
