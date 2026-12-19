<?php

declare(strict_types=1);

namespace Modules\Cart\Config;

use Modules\Cart\Application\Commands\AddItemToCart;
use Modules\Cart\Application\Commands\CleanupExpiredCarts;
use Modules\Cart\Application\Commands\ClearCart;
use Modules\Cart\Application\Commands\RemoveItemFromCart;
use Modules\Cart\Application\Commands\UpdateItemQuantity;
use Modules\Cart\Application\Contracts\CartReadQueryInterface;
use Modules\Cart\Domain\Contracts\CartItemRepositoryInterface;
use Modules\Cart\Domain\Contracts\CartRepositoryInterface;
use Modules\Cart\Infrastructure\Repositories\CartProductProjection;
use Modules\Cart\Infrastructure\Repositories\DatabaseCartItemRepository;
use Modules\Cart\Infrastructure\Repositories\DatabaseCartRepository;
use Modules\Cart\Infrastructure\Models\CartModel;
use Modules\Cart\Infrastructure\Models\CartItemModel;
use Modules\Cart\Application\Queries\CartReadQuery;

/**
 * Cart module service registration (CHK-001..006), invoked once at
 * pre_system by app/Config/Services::registerModules().
 *
 * register() may only register shared services/factories and subscribe
 * handlers on service('eventDispatcher') (Search/Identity module pattern).
 * The Cart module has NO inbound or outbound domain events (PRD §6.5 lists
 * none for the cart — cart mutation analytics events land with the future
 * Analytics module), so register() only (re)asserts the lazy factories — no
 * dispatcher side effects, no outbox/audit usage.
 *
 * Cross-module CONSUMED seams (PRD §8.3 — resolved lazily inside the
 * factories, never at registration time):
 *   - Modules\Catalog\Config\Services::publicCatalogQuery()
 *     (PublishedProductQueryInterface — published-product lookup by slug)
 *   - Modules\Catalog\Config\Services::productPricingQuery()
 *     (ProductPricingQueryInterface — live option/pricing reads)
 *   - Modules\License\Config\Services::licenseOptionQuery()
 *     (LicenseOptionQueryInterface — license template display names)
 *   - service('authorizer') / service('clock') / db() (shared kernel)
 *
 * Services resolve lazily (factories, shared by default) and are reachable
 * via `service('cartRepository')` etc. (Config\Modules 'services' alias) or
 * directly through Modules\Cart\Config\Services::xxx().
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004 CHK-005 CHK-006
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
            'cartRepository',
            static fn (): CartRepositoryInterface
                => new DatabaseCartRepository(new CartModel(), service('clock')),
        );

        self::factory(
            'cartItemRepository',
            static fn (): CartItemRepositoryInterface
                => new DatabaseCartItemRepository(new CartItemModel(), service('clock')),
        );

        self::factory(
            'cartReadQuery',
            static fn (): CartReadQueryInterface => new CartReadQuery(
                self::cartRepository(),
                self::cartItemRepository(),
                new CartProductProjection(db()),
                \Modules\Catalog\Config\Services::productPricingQuery(),
                \Modules\License\Config\Services::licenseOptionQuery(),
            ),
        );

        self::factory(
            'addItemToCart',
            static fn (): AddItemToCart => new AddItemToCart(
                self::cartRepository(),
                self::cartItemRepository(),
                \Modules\Catalog\Config\Services::publicCatalogQuery(),
                \Modules\Catalog\Config\Services::productPricingQuery(),
                service('authorizer'),
            ),
        );

        self::factory(
            'updateItemQuantity',
            static fn (): UpdateItemQuantity => new UpdateItemQuantity(
                self::cartItemRepository(),
                service('authorizer'),
            ),
        );

        self::factory(
            'removeItemFromCart',
            static fn (): RemoveItemFromCart => new RemoveItemFromCart(
                self::cartItemRepository(),
                service('authorizer'),
            ),
        );

        self::factory(
            'clearCart',
            static fn (): ClearCart => new ClearCart(
                self::cartRepository(),
                self::cartItemRepository(),
                service('authorizer'),
            ),
        );

        self::factory(
            'cleanupExpiredCarts',
            static fn (): CleanupExpiredCarts => new CleanupExpiredCarts(
                self::cartRepository(),
                service('clock'),
            ),
        );
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; CI4 'services' alias resolves
    // service('cartRepository') / service('cartReadQuery') etc. here)
    // ----------------------------------------------------------------

    public static function cartRepository(bool $fresh = false): CartRepositoryInterface
    {
        return self::resolve('cartRepository', CartRepositoryInterface::class, $fresh);
    }

    public static function cartItemRepository(bool $fresh = false): CartItemRepositoryInterface
    {
        return self::resolve('cartItemRepository', CartItemRepositoryInterface::class, $fresh);
    }

    public static function cartReadQuery(bool $fresh = false): CartReadQueryInterface
    {
        return self::resolve('cartReadQuery', CartReadQueryInterface::class, $fresh);
    }

    // $fresh defaults TRUE for every use case that captures
    // service('authorizer') in its factory closure: the authorizer is
    // REQUEST-scoped (ActorContextFilter rebinds it per request), so a
    // process-cached use case would keep the FIRST request's actor and
    // deny every later user (object-level IDOR check names the stale
    // actor). Stateless deps (repos, queries) stay cached.
    public static function addItemToCart(bool $fresh = true): AddItemToCart
    {
        return self::resolve('addItemToCart', AddItemToCart::class, $fresh);
    }

    public static function updateItemQuantity(bool $fresh = true): UpdateItemQuantity
    {
        return self::resolve('updateItemQuantity', UpdateItemQuantity::class, $fresh);
    }

    public static function removeItemFromCart(bool $fresh = true): RemoveItemFromCart
    {
        return self::resolve('removeItemFromCart', RemoveItemFromCart::class, $fresh);
    }

    public static function clearCart(bool $fresh = true): ClearCart
    {
        return self::resolve('clearCart', ClearCart::class, $fresh);
    }

    public static function cleanupExpiredCarts(bool $fresh = false): CleanupExpiredCarts
    {
        return self::resolve('cleanupExpiredCarts', CleanupExpiredCarts::class, $fresh);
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
