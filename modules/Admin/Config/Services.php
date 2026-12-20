<?php

declare(strict_types=1);

namespace Modules\Admin\Config;

use Common\Contracts\AuditWriterInterface;
use Modules\Admin\Application\Contracts\AuditLogQueryInterface;
use Modules\Admin\Application\Contracts\UsersMonitorQueryInterface;
use Modules\Admin\Application\Queries\AuditLogQuery;
use Modules\Admin\Application\Queries\UsersMonitorQuery;
use Modules\Admin\Domain\Contracts\AuditLogRepositoryInterface;
use Modules\Admin\Infrastructure\Audit\DatabaseAuditWriter;
use Modules\Admin\Infrastructure\Repositories\DatabaseAuditLogRepository;

/**
 * Admin module service registration (ADM), invoked once at pre_system by
 * app/Config/Services::registerModules().
 *
 * register() may only register shared services/factories (Search-module
 * pattern). No domain-event subscriptions: the Admin module is read +
 * audit — it consumes nothing from the dispatcher (ADR-0012 writer is
 * pulled by other modules' use-cases, not pushed via events).
 *
 * ---------------------------------------------------------------------------
 * KERNEL WIRING (for the MAIN AGENT — do not edit app/Config from here):
 * ---------------------------------------------------------------------------
 * `service('auditWriter')` still resolves Common\Audit\NullAuditWriter
 * until app/Config/Services::auditWriter() is rewired by the kernel owner
 * from
 *     return new \Common\Audit\NullAuditWriter();
 * to
 *     return \Modules\Admin\Config\Services::auditWriter();
 * (guarding with class_exists the way outbox() does — see the
 * DatabaseOutbox KERNEL WIRING NOTE precedent). Until then, cross-module
 * callers of service('auditWriter') keep hitting the no-op writer; this
 * module's factories are already in place. This file MUST NOT edit the
 * kernel file (ADR-0012).
 * ---------------------------------------------------------------------------
 *
 * @covers ADM
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        // audit_logs append-only store (shared db() handle joins the
        // caller's transaction).
        self::factory(
            'auditLogRepository',
            static fn (): AuditLogRepositoryInterface
                => new DatabaseAuditLogRepository(db()),
        );

        // THE AuditWriterInterface implementation (ADR-0012): stamps the
        // CURRENT ActorContext (actor id + groups + correlation id) and
        // scrubs context before appending through the repository above.
        self::factory(
            'auditWriter',
            static fn (): AuditWriterInterface
                => new DatabaseAuditWriter(
                    self::auditLogRepository(),
                    service('clock'),
                    service('actorContext'),
                ),
        );

        // Audit viewer / dashboard summary read seam.
        self::factory(
            'auditLogQuery',
            static fn (): AuditLogQueryInterface
                => new AuditLogQuery(self::auditLogRepository(), service('clock')),
        );

        // Users monitor: read-only projection over Shield's users table —
        // SQL lives in the Infrastructure read repository (ERN-5).
        self::factory(
            'usersMonitorQuery',
            static fn (): UsersMonitorQueryInterface
                => new UsersMonitorQuery(new DatabaseUsersMonitorRead()),
        );
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; accessors below resolve shared
    // instances — service('auditWriter') style lookups land here only
    // AFTER the kernel rewiring described above).
    // ----------------------------------------------------------------

    /** Append-only audit_logs store. */
    public static function auditLogRepository(bool $fresh = false): AuditLogRepositoryInterface
    {
        return self::resolve('auditLogRepository', AuditLogRepositoryInterface::class, $fresh);
    }

    /** Real Common\Contracts\AuditWriterInterface implementation (ADR-0012). */
    public static function auditWriter(bool $fresh = false): AuditWriterInterface
    {
        return self::resolve('auditWriter', AuditWriterInterface::class, $fresh);
    }

    /** Audit viewer read seam (gates ADMIN_AUDIT_READ at Presentation). */
    public static function auditLogQuery(bool $fresh = false): AuditLogQueryInterface
    {
        return self::resolve('auditLogQuery', AuditLogQueryInterface::class, $fresh);
    }

    /** Users monitor read seam (gates ADMIN_USERS_MANAGE at Presentation). */
    public static function usersMonitorQuery(bool $fresh = false): UsersMonitorQueryInterface
    {
        return self::resolve('usersMonitorQuery', UsersMonitorQueryInterface::class, $fresh);
    }

    // ----------------------------------------------------------------

    private static function factory(string $name, \Closure $make): void
    {
        self::$factories[$name] = $make;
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
