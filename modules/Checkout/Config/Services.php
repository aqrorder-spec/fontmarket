<?php

declare(strict_types=1);

namespace Modules\Checkout\Config;

use Modules\Cart\Application\Contracts\CartReadQueryInterface;
use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Checkout\Application\Commands\AbandonCheckout;
use Modules\Checkout\Application\Commands\ApplyCouponToCheckout;
use Modules\Checkout\Application\Commands\ConfirmCheckout;
use Modules\Checkout\Application\Commands\InitiateCheckout;
use Modules\Checkout\Application\Commands\RemoveCouponFromCheckout;
use Modules\Checkout\Application\Contracts\CheckoutSessionQueryInterface;
use Modules\Checkout\Application\Queries\CheckoutSessionQuery;
use Modules\Checkout\Domain\Contracts\CheckoutAssetVersionResolverInterface;
use Modules\Checkout\Domain\Contracts\CheckoutProductProjectionInterface;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Checkout\Infrastructure\CheckoutAssetVersionResolver;
use Modules\Checkout\Infrastructure\OrderPlacementProvider;
use Modules\Checkout\Infrastructure\PaymentProvider;
use Modules\Checkout\Infrastructure\Repositories\CheckoutProductProjection;
use Modules\Checkout\Infrastructure\Repositories\DatabaseCheckoutSessionRepository;
use Modules\Checkout\Infrastructure\Models\CheckoutSessionModel;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\Payment\Application\DTO\PaymentStatusView;

/**
 * Checkout module service registration (CHK-001..004), invoked once at
 * pre_system by app/Config/Services::registerModules().
 *
 * register() may only register shared services/factories and subscribe
 * handlers on service('eventDispatcher') (Search/Identity module
 * pattern). The Checkout module has NO inbound domain-event
 * subscriptions (PRD §8.3 — Checkout only EMITS checkout.started /
 * checkout.confirmed through the outbox), so register() registers
 * factories only — no dispatcher side effects.
 *
 * Cross-module CONSUMED seams (PRD §8.3 — resolved lazily inside the
 * factories, never at registration time):
 *   - Modules\Cart\Config\Services::cartReadQuery()
 *     (CartReadQueryInterface — validated cart view at initiation)
 *   - Modules\Catalog\Config\Services::productPricingQuery()
 *     (ProductPricingQueryInterface — live option/pricing revalidation)
 *   - Modules\License\Config\Services::licenseOptionQuery()
 *     (LicenseOptionQueryInterface — license terms snapshot)
 *   - Modules\Asset\Config\Services::{productAssetRepository,
 *     assetRepository, assetVersionRepository()} (asset-version pin)
 *   - Modules\Order\Config\Services::placeOrder() via the guarded
 *     OrderPlacementProvider (frozen PlaceOrderInterface seam)
 *   - Modules\Payment\Config\Services::{initiatePayment,
 *     paymentStatusQuery(), providerCapabilityQuery()} via the guarded
 *     PaymentProvider (frozen InitiatePaymentInterface /
 *     PaymentStatusQueryInterface / ProviderCapabilityQueryInterface
 *     seams — wave-8 parallel sibling; the guard keeps initiation/reads
 *     alive before the sibling merges; providerCapabilityQuery is the
 *     session-17 pre-order route preflight, ADR-0025)
 *   - service('authorizer') / service('outbox') / db() (shared kernel)
 *
 * Services resolve lazily (factories, shared by default) and are
 * reachable via `service('initiateCheckout')` etc. (Config\Modules
 * 'services' alias) or directly through
 * Modules\Checkout\Config\Services::initiateCheckout().
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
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
            'checkoutSessionRepository',
            static fn (): CheckoutSessionRepositoryInterface
                => new DatabaseCheckoutSessionRepository(new CheckoutSessionModel()),
        );

        self::factory(
            'checkoutProductProjection',
            static fn (): CheckoutProductProjectionInterface
                => new CheckoutProductProjection(db()),
        );

        self::factory(
            'checkoutAssetVersionResolver',
            static fn (): CheckoutAssetVersionResolverInterface
                => new CheckoutAssetVersionResolver(
                    \Modules\Asset\Config\Services::productAssetRepository(),
                    \Modules\Asset\Config\Services::assetRepository(),
                    \Modules\Asset\Config\Services::assetVersionRepository(),
                ),
        );

        self::factory(
            'initiateCheckout',
            static fn (): InitiateCheckout => new InitiateCheckout(
                self::checkoutSessionRepository(),
                \Modules\Cart\Config\Services::cartReadQuery(),
                service('authorizer'),
                service('outbox'),
                service('clock'),
            ),
        );

        self::factory(
            'confirmCheckout',
            static fn (): ConfirmCheckout => new ConfirmCheckout(
                self::checkoutSessionRepository(),
                \Modules\Catalog\Config\Services::productPricingQuery(),
                self::checkoutProductProjection(),
                \Modules\License\Config\Services::licenseOptionQuery(),
                self::checkoutAssetVersionResolver(),
                OrderPlacementProvider::placeOrder(),
                PaymentProvider::initiatePayment(),
                // session-17 P0 (ADR-0025): pre-order payment-route
                // capability seam — provider x currency refused BEFORE
                // any order row exists (guarded bridge, same pattern).
                PaymentProvider::providerCapabilityQuery(),
                service('authorizer'),
                service('outbox'),
                \Modules\Promotion\Config\Services::cartPromotion(),
                \Modules\Promotion\Config\Services::couponRedemptionRecorder(),
            ),
        );

        self::factory(
            'applyCouponToCheckout',
            static fn (): ApplyCouponToCheckout => new ApplyCouponToCheckout(
                self::checkoutSessionRepository(),
                \Modules\Promotion\Config\Services::cartPromotion(),
                service('authorizer'),
                self::checkoutSessionQuery(),
            ),
        );

        self::factory(
            'removeCouponFromCheckout',
            static fn (): RemoveCouponFromCheckout => new RemoveCouponFromCheckout(
                self::checkoutSessionRepository(),
                service('authorizer'),
                self::checkoutSessionQuery(),
            ),
        );

        self::factory(
            'abandonCheckout',
            static fn (): AbandonCheckout => new AbandonCheckout(
                self::checkoutSessionRepository(),
                service('authorizer'),
            ),
        );

        self::factory(
            'checkoutSessionQuery',
            static fn (): CheckoutSessionQueryInterface => new CheckoutSessionQuery(
                self::checkoutSessionRepository(),
                // Lazy guarded Payment seam — resolved only for sessions
                // that actually hold an order (parallel-wave safe).
                static fn (int $orderId): ?PaymentStatusView
                    => PaymentProvider::paymentStatusQuery()->statusForOrder($orderId),
            ),
        );
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; CI4 'services' alias resolves
    // service('initiateCheckout') / service('confirmCheckout') etc. here)
    // ----------------------------------------------------------------

    public static function checkoutSessionRepository(bool $fresh = false): CheckoutSessionRepositoryInterface
    {
        return self::resolve('checkoutSessionRepository', CheckoutSessionRepositoryInterface::class, $fresh);
    }

    public static function checkoutProductProjection(bool $fresh = false): CheckoutProductProjectionInterface
    {
        return self::resolve('checkoutProductProjection', CheckoutProductProjectionInterface::class, $fresh);
    }

    public static function checkoutAssetVersionResolver(bool $fresh = false): CheckoutAssetVersionResolverInterface
    {
        return self::resolve('checkoutAssetVersionResolver', CheckoutAssetVersionResolverInterface::class, $fresh);
    }

    public static function initiateCheckout(bool $fresh = true): InitiateCheckout
    {
        return self::resolve('initiateCheckout', InitiateCheckout::class, $fresh);
    }

    public static function confirmCheckout(bool $fresh = true): ConfirmCheckout
    {
        return self::resolve('confirmCheckout', ConfirmCheckout::class, $fresh);
    }

    public static function abandonCheckout(bool $fresh = true): AbandonCheckout
    {
        return self::resolve('abandonCheckout', AbandonCheckout::class, $fresh);
    }

    public static function applyCouponToCheckout(bool $fresh = true): ApplyCouponToCheckout
    {
        return self::resolve('applyCouponToCheckout', ApplyCouponToCheckout::class, $fresh);
    }

    public static function removeCouponFromCheckout(bool $fresh = true): RemoveCouponFromCheckout
    {
        return self::resolve('removeCouponFromCheckout', RemoveCouponFromCheckout::class, $fresh);
    }

    /**
     * Cross-module session read contract (this module's landing page).
     */
    public static function checkoutSessionQuery(bool $fresh = false): CheckoutSessionQueryInterface
    {
        return self::resolve('checkoutSessionQuery', CheckoutSessionQueryInterface::class, $fresh);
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
