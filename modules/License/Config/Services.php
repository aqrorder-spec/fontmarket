<?php

declare(strict_types=1);

namespace Modules\License\Config;

use Common\Events\DomainEvent;
use Modules\License\Application\Commands\ChangeEntitlementStatus;
use Modules\License\Application\Commands\IssueEntitlementsForOrder;
use Modules\License\Application\Contracts\EntitlementQueryInterface;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\License\Application\Contracts\LicenseReceiptQueryInterface;
use Modules\License\Domain\Contracts\EntitlementRepositoryInterface;
use Modules\License\Domain\Contracts\LicenseSnapshotRepositoryInterface;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Throwable;

/**
 * License module service registration (LIC-001, LIC-003..006).
 *
 * register() is invoked once at pre_system by Config\Services::registerModules()
 * and may only share services through this own BaseService-style registry
 * and subscribe handlers on service('eventDispatcher') (Identity/Search
 * module pattern).
 *
 * Domain-event subscription (PRD §8.3/§8.4 — entitlement issuance flow):
 *   order.paid -> entitlement issuance (LIC-003). The subscription runs
 *   post-commit via the future OutboxProcessor; the handler is idempotent
 * (one entitlement per order item, invariant 6) and NEVER breaks the
 * dispatching (Payment/Order) module — failures degrade to logged retries
 * (eventual consistency; manual retry path: spark
 * license:issue-entitlements {orderId}).
 *
 * Event-name/payload contract (Order module reconciliation point):
 *   name: 'order.paid' (module.entity_action convention)
 *   payload: ['order_id' => int, ...]
 *
 * @covers LIC-001 LIC-003 LIC-004 LIC-005 LIC-006
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        self::factory(
            'licenseTemplateRepository',
            static fn (): LicenseTemplateRepositoryInterface
                => \Modules\License\Infrastructure\DatabaseProvider::licenseTemplateRepository(),
        );

        self::factory(
            'licenseOptionQuery',
            static fn (): LicenseOptionQueryInterface
                => \Modules\License\Infrastructure\DatabaseProvider::licenseOptionQuery(),
        );

        self::factory(
            'licenseSnapshotRepository',
            static fn (): LicenseSnapshotRepositoryInterface
                => \Modules\License\Infrastructure\DatabaseProvider::licenseSnapshotRepository(),
        );

        self::factory(
            'entitlementRepository',
            static fn (): EntitlementRepositoryInterface
                => \Modules\License\Infrastructure\DatabaseProvider::entitlementRepository(),
        );

        self::factory(
            'entitlementQuery',
            static fn (): EntitlementQueryInterface
                => \Modules\License\Infrastructure\DatabaseProvider::entitlementQuery(),
        );

        self::factory(
            'licenseReceiptQuery',
            static fn (): LicenseReceiptQueryInterface
                => \Modules\License\Infrastructure\DatabaseProvider::licenseReceiptQuery(),
        );

        self::factory(
            'issueEntitlements',
            static fn (): IssueEntitlementsForOrder
                => \Modules\License\Infrastructure\DatabaseProvider::issueEntitlements(),
        );

        self::factory(
            'changeEntitlementStatus',
            static fn (): ChangeEntitlementStatus
                => \Modules\License\Infrastructure\DatabaseProvider::changeEntitlementStatus(),
        );

        // ------------------------------------------------------------
        // Order domain-event subscription (entitlement issuance, LIC-003)
        // ------------------------------------------------------------

        $issuanceHandler = static function (DomainEvent $event): void {
            $payload  = $event->payload();
            $orderId  = (int) ($payload['order_id'] ?? 0);

            if ($orderId <= 0) {
                log_message('error', '[license] order.paid event without order_id (dropped).');

                return;
            }

            try {
                // Idempotent: already-issued items are skipped; orders that
                // pre-date part 3 or non-issuing statuses return 0 safely.
                self::issueEntitlements()->issue($orderId);
            } catch (Throwable $failure) {
                // Never break the dispatching (Payment/Order) module;
                // eventual consistency is reconciled by the manual retry
                // command (spark license:issue-entitlements {orderId}).
                log_message(
                    'error',
                    '[license] entitlement issuance failed for order#{id}: {msg}',
                    ['id' => $orderId, 'msg' => $failure->getMessage()],
                );
            }
        };

        service('eventDispatcher')->subscribe('order.paid', $issuanceHandler);
    }

    public static function licenseTemplateRepository(bool $fresh = false): LicenseTemplateRepositoryInterface
    {
        return self::resolve('licenseTemplateRepository', LicenseTemplateRepositoryInterface::class, $fresh);
    }

    public static function licenseOptionQuery(bool $fresh = false): LicenseOptionQueryInterface
    {
        return self::resolve('licenseOptionQuery', LicenseOptionQueryInterface::class, $fresh);
    }

    public static function licenseSnapshotRepository(bool $fresh = false): LicenseSnapshotRepositoryInterface
    {
        return self::resolve('licenseSnapshotRepository', LicenseSnapshotRepositoryInterface::class, $fresh);
    }

    public static function entitlementRepository(bool $fresh = false): EntitlementRepositoryInterface
    {
        return self::resolve('entitlementRepository', EntitlementRepositoryInterface::class, $fresh);
    }

    /** Purchase-library read seam (LIC-004; consumed by Delivery later). */
    public static function entitlementQuery(bool $fresh = false): EntitlementQueryInterface
    {
        return self::resolve('entitlementQuery', EntitlementQueryInterface::class, $fresh);
    }

    /** License receipt read seam (LIC-006). */
    public static function licenseReceiptQuery(bool $fresh = false): LicenseReceiptQueryInterface
    {
        return self::resolve('licenseReceiptQuery', LicenseReceiptQueryInterface::class, $fresh);
    }

    /** Entitlement issuance command (LIC-003; idempotent by design). */
    public static function issueEntitlements(bool $fresh = false): IssueEntitlementsForOrder
    {
        return self::resolve('issueEntitlements', IssueEntitlementsForOrder::class, $fresh);
    }

    /** Parameterized entitlement status change (LIC-005; DEC-012 TBD policy). */
    public static function changeEntitlementStatus(bool $fresh = false): ChangeEntitlementStatus
    {
        return self::resolve('changeEntitlementStatus', ChangeEntitlementStatus::class, $fresh);
    }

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
