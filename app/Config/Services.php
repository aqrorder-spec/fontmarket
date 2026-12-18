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
    public static function registerModules(): void
    {
        $modules = config(Modules::class)->modules ?? [
            'Identity', 'Creator', 'License', 'Catalog', 'Asset', 'Search',
            'Cart', 'Order', 'Checkout', 'Payment', 'Delivery', 'Finance',
            'Notification', 'Analytics', 'Admin', 'Settings',
        ];

        foreach ($modules as $module) {
            $registrar = 'Modules\\' . $module . '\\Config\\Services';

            if (class_exists($registrar) && method_exists($registrar, 'register')) {
                $registrar::register();
            }
        }
    }
}
