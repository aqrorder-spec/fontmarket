<?php

declare(strict_types=1);

namespace Modules\Order\Config;

use Modules\Order\Application\Commands\MutateOrderStatus;
use Modules\Order\Application\Commands\PlaceOrder;
use Modules\Order\Application\Contracts\OrderQueryInterface;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Modules\Order\Application\Contracts\PlaceOrderInterface;
use Modules\Order\Application\Queries\OrderQuery;
use Modules\Order\Application\Queries\OrderSnapshotQuery;
use Modules\Order\Domain\Contracts\OrderItemRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderStatusHistoryRepositoryInterface;
use Modules\Order\Infrastructure\DatabaseProvider;

/**
 * Order module service registration (PAY-001; CHK-003/CHK-004), invoked
 * once at pre_system by app/Config/Services::registerModules().
 *
 * register() may only register shared services/factories and subscribe
 * handlers on service('eventDispatcher'). The Order module has NO inbound
 * domain-event subscriptions (PRD §8.3 — Order only EMITS order.* events
 * through the outbox), so register() registers factories only.
 *
 * THE cross-module service names other modules resolve:
 *   - Checkout:      service('placeOrder')         — order placement seam
 *   - Payment:       service('orderStatusMutation'), service('orderSnapshotQuery')
 *   - License p3:    service('orderStatusMutation') (markFulfilled), service('orderSnapshotQuery')
 *   - Finance:       service('orderSnapshotQuery'), service('orderQuery')
 *   - Admin monitor: service('orderQuery')
 *
 * @covers PAY-001 CHK-003 CHK-004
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
            'orderRepository',
            static fn (): OrderRepositoryInterface
                => DatabaseProvider::orderRepository(),
        );

        self::factory(
            'orderItemRepository',
            static fn (): OrderItemRepositoryInterface
                => DatabaseProvider::orderItemRepository(),
        );

        self::factory(
            'orderStatusHistoryRepository',
            static fn (): OrderStatusHistoryRepositoryInterface
                => DatabaseProvider::orderStatusHistoryRepository(),
        );

        self::factory(
            'placeOrder',
            static fn (): PlaceOrderInterface
                => new PlaceOrder(
                    self::orderRepository(),
                    self::orderStatusHistoryRepository(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
        );

        self::factory(
            'orderQuery',
            static fn (): OrderQueryInterface
                => new OrderQuery(
                    self::orderRepository(),
                    self::orderItemRepository(),
                    self::orderStatusHistoryRepository(),
                ),
        );

        self::factory(
            'orderSnapshotQuery',
            static fn (): OrderSnapshotQueryInterface
                => new OrderSnapshotQuery(
                    self::orderRepository(),
                    self::orderItemRepository(),
                ),
        );

        self::factory(
            'orderStatusMutation',
            static fn (): OrderStatusMutationInterface
                => new MutateOrderStatus(
                    self::orderRepository(),
                    self::orderStatusHistoryRepository(),
                    service('outbox'),
                    service('auditWriter'),
                    service('clock'),
                ),
        );
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; CI4 'services' alias resolves
    // service('placeOrder') / service('orderQuery') / etc. here)
    // ----------------------------------------------------------------

    public static function orderRepository(bool $fresh = false): OrderRepositoryInterface
    {
        return self::resolve('orderRepository', OrderRepositoryInterface::class, $fresh);
    }

    public static function orderItemRepository(bool $fresh = false): OrderItemRepositoryInterface
    {
        return self::resolve('orderItemRepository', OrderItemRepositoryInterface::class, $fresh);
    }

    public static function orderStatusHistoryRepository(bool $fresh = false): OrderStatusHistoryRepositoryInterface
    {
        return self::resolve('orderStatusHistoryRepository', OrderStatusHistoryRepositoryInterface::class, $fresh);
    }

    /**
     * Cross-module placement command seam (Checkout; PAY-001/CHK-004).
     */
    public static function placeOrder(bool $fresh = false): PlaceOrderInterface
    {
        return self::resolve('placeOrder', PlaceOrderInterface::class, $fresh);
    }

    /**
     * Cross-module read seam (buyer account, admin monitor; PAY-001).
     */
    public static function orderQuery(bool $fresh = false): OrderQueryInterface
    {
        return self::resolve('orderQuery', OrderQueryInterface::class, $fresh);
    }

    /**
     * Cross-module snapshot seam (License p3 / Finance / Payment).
     */
    public static function orderSnapshotQuery(bool $fresh = false): OrderSnapshotQueryInterface
    {
        return self::resolve('orderSnapshotQuery', OrderSnapshotQueryInterface::class, $fresh);
    }

    /**
     * Cross-module status-machine seam (Payment / License p3 / scheduler).
     */
    public static function orderStatusMutation(bool $fresh = false): OrderStatusMutationInterface
    {
        return self::resolve('orderStatusMutation', OrderStatusMutationInterface::class, $fresh);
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
