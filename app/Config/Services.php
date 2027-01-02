<?php

namespace Config;

use CodeIgniter\Config\BaseService;
use Common\Authorization\ActorContextFactory;
use Common\Authorization\Authorizer;
use Common\Events\EventDispatcher;
use Common\Time\SystemClock;

/**
 * Services Configuration file (FontMarket).
 *
 * Shared-kernel services are defined here (PRD §9.4 explicit seam).
 * Module-local services are registered by each module's Config/Services.php
 * (explicit wiring; see docs/PLAN.md §1). Cross-module contracts
 * (outbox/audit) fall back to Null implementations until their owning
 * modules land (ADR-0011/ADR-0012).
 */
class Services extends BaseService
{
    /**
     * Migration runner service override (audit instrument + normal path).
     *
     * FM_DEBUG_MIGRATE=1 swaps in Tests\Support\DebugMigrationRunner, which
     * logs every regress() with its calling stack — used to attribute the
     * mid-suite history wipes during the 2026-12-19 CI audit. Otherwise this
     * delegates to the stock framework factory with identical behavior.
     */
    public static function migrations($config = null, $db = null, bool $getShared = false)
    {
        if ($getShared) {
            return \CodeIgniter\Config\Services::migrations($config, $db, true);
        }

        if (getenv('FM_DEBUG_MIGRATE') && class_exists(\Tests\Support\DebugMigrationRunner::class)) {
            $config ??= new \Config\Migrations();

            return new \Tests\Support\DebugMigrationRunner($config, $db);
        }

        return \CodeIgniter\Config\Services::migrations($config, $db, false);
    }

    public static function clock($getShared = true): \Common\Time\Clock
    {
        if ($getShared) {
            return static::getSharedInstance('clock');
        }

        return new SystemClock();
    }

    public static function actorContext($getShared = true): ?\Common\Authorization\ActorContext
    {
        if ($getShared) {
            return static::getSharedInstance('actorContext');
        }

        return ActorContextFactory::build();
    }

    public static function authorizer($getShared = true): \Common\Authorization\Authorizer
    {
        if ($getShared) {
            return static::getSharedInstance('authorizer');
        }

        $context = static::actorContext();

        return $context === null
            ? Authorizer::forGuest()
            : Authorizer::forActor($context);
    }

    public static function eventDispatcher($getShared = true): \Common\Events\EventDispatcher
    {
        if ($getShared) {
            return static::getSharedInstance('eventDispatcher');
        }

        return new EventDispatcher();
    }

    /**
     * Transactional outbox (ADR-0011). The Notification module landed
     * (wave 5) and owns the real outbox_events implementation; resolve it
     * through the module registrar with a graceful fallback to NullOutbox
     * if the module tree is absent (e.g. pruned deployments).
     */
    public static function outbox($getShared = true): \Common\Contracts\OutboxInterface
    {
        if ($getShared) {
            return static::getSharedInstance('outbox');
        }

        if (class_exists(\Modules\Notification\Config\Services::class)
            && method_exists(\Modules\Notification\Config\Services::class, 'databaseOutbox')) {
            return \Modules\Notification\Config\Services::databaseOutbox();
        }

        return new \Common\Outbox\NullOutbox();
    }

    /**
     * Email transport (AUTH-002 batch): the shared-kernel seam for email
     * delivery. The Notification module owns the production implementation
     * (CiEmailSender over service('email')); the Identity module's
     * security-email commands (verification + password reset) consume the
     * same seam — cross-module contracts belong to the kernel, never
     * module-to-module (outbox/audit pattern). Fallback: NullEmailSender
     * when the Notification tree is absent (pruned deployment).
     */
    public static function emailSender($getShared = true): \Common\Contracts\EmailSenderInterface
    {
        if ($getShared) {
            return static::getSharedInstance('emailSender');
        }

        if (class_exists(\Modules\Notification\Config\Services::class)
            && method_exists(\Modules\Notification\Config\Services::class, 'emailSender')) {
            return \Modules\Notification\Config\Services::emailSender();
        }

        return new \Common\Email\NullEmailSender();
    }

    /**
     * Marketplace capability resolver (MOM-03; SSOT §7.1 kernel-contract
     * pattern — cross-module contracts live in the kernel, the Settings
     * module owns the implementation). Consumers resolve structured
     * capability decisions WITHOUT importing Settings module internals.
     * Fallback: FailClosedMarketplace when the Settings tree is absent —
     * the operating-mode plane never silently passes in a pruned
     * deployment.
     */
    public static function capabilityResolver($getShared = true): \Common\Contracts\CapabilityResolverInterface
    {
        if ($getShared) {
            return static::getSharedInstance('capabilityResolver');
        }

        if (class_exists(\Modules\Settings\Config\Services::class)
            && method_exists(\Modules\Settings\Config\Services::class, 'capabilityResolver')) {
            return \Modules\Settings\Config\Services::capabilityResolver();
        }

        return new \Common\Marketplace\FailClosedMarketplace();
    }

    /**
     * Marketplace capability guard (MOM-03; SSOT §7.5 enforcement seam —
     * use cases assert BEFORE state mutation). Fallback: the same
     * FailClosedMarketplace instance type (configMissing refusal — a
     * pruned deployment never lets a capability-gated flow run).
     */
    public static function capabilityGuard($getShared = true): \Common\Contracts\CapabilityGuardInterface
    {
        if ($getShared) {
            return static::getSharedInstance('capabilityGuard');
        }

        if (class_exists(\Modules\Settings\Config\Services::class)
            && method_exists(\Modules\Settings\Config\Services::class, 'capabilityGuard')) {
            return \Modules\Settings\Config\Services::capabilityGuard();
        }

        return new \Common\Marketplace\FailClosedMarketplace();
    }

    /**
     * Operating-mode provider (MOM-03; SSOT §7.1): the current mode +
     * active config version for navigation/projection consumers
     * (MOM-04+). Fallback: FailClosedMarketplace (configMissing).
     */
    public static function operatingModeProvider($getShared = true): \Common\Contracts\OperatingModeProviderInterface
    {
        if ($getShared) {
            return static::getSharedInstance('operatingModeProvider');
        }

        if (class_exists(\Modules\Settings\Config\Services::class)
            && method_exists(\Modules\Settings\Config\Services::class, 'operatingModeProvider')) {
            return \Modules\Settings\Config\Services::operatingModeProvider();
        }

        return new \Common\Marketplace\FailClosedMarketplace();
    }

    /**
     * Marketplace seller navigation projection (MOM-04; SSOT §5 "Navigation"):
     * server-side page projection from the code-defined page registry,
     * effective capabilities and the actor's permission snapshot. UX ONLY —
     * endpoints enforce through the capability guards. Fallback:
     * HiddenMarketplaceNavigation (a pruned deployment shows no seller nav).
     */
    public static function marketplaceNavigation($getShared = true): \Common\Contracts\MarketplaceNavigationInterface
    {
        if ($getShared) {
            return static::getSharedInstance('marketplaceNavigation');
        }

        if (class_exists(\Modules\Settings\Config\Services::class)
            && method_exists(\Modules\Settings\Config\Services::class, 'marketplaceNavigation')) {
            return \Modules\Settings\Config\Services::marketplaceNavigation();
        }

        return new \Common\Marketplace\HiddenMarketplaceNavigation();
    }

    /**
     * Audit writer (ADR-0012). The Admin module landed (wave 6) and owns
     * the real audit_logs implementation; resolve it through the module
     * registrar with a graceful fallback to NullAuditWriter if the module
     * tree is absent.
     */
    public static function auditWriter($getShared = true): \Common\Contracts\AuditWriterInterface
    {
        if ($getShared) {
            return static::getSharedInstance('auditWriter');
        }

        if (class_exists(\Modules\Admin\Config\Services::class)
            && method_exists(\Modules\Admin\Config\Services::class, 'auditWriter')) {
            return \Modules\Admin\Config\Services::auditWriter();
        }

        return new \Common\Audit\NullAuditWriter();
    }

    // --------------------------------------------------------------------
    // Module registration (explicit; modules self-register services,
    // repository bindings, and domain-event subscriptions)
    // --------------------------------------------------------------------

    /**
     * Invokes Modules\<Name>\Config\Services::register() for every installed
     * module (safe no-op when a module directory is absent). Called once at
     * pre_system (see app/Config/Events.php).
     *
     * Module register() bodies may only:
     *   - register shared services/factories,
     *   - subscribe handlers on service('eventDispatcher'),
     *   - rebind Common\Contracts\* implementations.
     */
    /** PM5-REM-01: set by the first pass — pre_system (web) OR pre_command (CLI). */
    private static bool $modulesRegistered = false;

    public static function registerModules(): void
    {
        // Idempotent: pre_system fires once per request, but pre_command
        // fires for EVERY command the Tasks runner executes in one process —
        // a second pass would append every module's subscribers twice.
        if (self::$modulesRegistered) {
            return;
        }

        self::$modulesRegistered = true;

        $modules = config(Modules::class)->modules ?? [
            'Identity', 'Creator', 'License', 'Catalog', 'Asset', 'Search',
            'Cart', 'Order', 'Checkout', 'Payment', 'Delivery', 'Finance',
            'Notification', 'Analytics', 'Promotion', 'Engagement', 'Admin',
            'Settings', 'Localization', 'Tax', 'Content',
        ];

        foreach ($modules as $module) {
            $registrar = 'Modules\\' . $module . '\\Config\\Services';

            if (class_exists($registrar) && method_exists($registrar, 'register')) {
                $registrar::register();
            }
        }
    }
}
