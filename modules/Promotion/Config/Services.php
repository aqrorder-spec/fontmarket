<?php

declare(strict_types=1);

namespace Modules\Promotion\Config;

use Modules\Promotion\Application\Commands\CreateCoupon;
use Modules\Promotion\Application\Commands\EvaluateCoupon;
use Modules\Promotion\Application\Commands\RecordCouponRedemption;
use Modules\Promotion\Application\Commands\SetCouponActive;
use Modules\Promotion\Application\Commands\UpdateCoupon;
use Modules\Promotion\Application\Contracts\CartPromotionInterface;
use Modules\Promotion\Application\Contracts\CouponRedemptionRecorderInterface;
use Modules\Promotion\Application\Contracts\CouponQueryInterface;
use Modules\Promotion\Application\Queries\CouponQuery;
use Modules\Promotion\Domain\Contracts\CouponRedemptionRepositoryInterface;
use Modules\Promotion\Domain\Contracts\CouponRepositoryInterface;
use Modules\Promotion\Infrastructure\Models\CouponModel;
use Modules\Promotion\Infrastructure\Models\CouponRedemptionModel;
use Modules\Promotion\Infrastructure\Repositories\DatabaseCouponRedemptionRepository;
use Modules\Promotion\Infrastructure\Repositories\DatabaseCouponRepository;

/**
 * Promotion module service registration (PRD §6.10 MKT; approved Phase-6
 * batch 2026-12-21), invoked once at pre_system by
 * app/Config/Services::registerModules().
 *
 * register() registers shared factories only (Search/Checkout module
 * pattern): the module has NO inbound domain-event subscriptions — it
 * exposes two frozen OUTBOUND seams consumed by Checkout
 * (CartPromotionInterface::evaluate + CouponRedemptionRecorderInterface::
 * record) plus its own admin surface.
 *
 * Cache policy (ADR-0019): the module is a SOURCE OF TRUTH (owns coupons/
 * redemptions tables) and deliberately carries NO cache tokens — coupon
 * correctness at checkout outranks read frequency (enforced by
 * NoCacheInSourceOfTruthModulesTest, Promotion added to the guard list).
 *
 * @covers MKT-001 MKT-002 MKT-003 MKT-004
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
            'couponRepository',
            static fn (): CouponRepositoryInterface
                => new DatabaseCouponRepository(new CouponModel(), new CouponRedemptionModel()),
        );

        self::factory(
            'couponRedemptionRepository',
            static fn (): CouponRedemptionRepositoryInterface
                => new DatabaseCouponRedemptionRepository(new CouponRedemptionModel()),
        );

        self::factory(
            'couponQuery',
            static fn (): CouponQueryInterface => new CouponQuery(
                self::couponRepository(),
                self::couponRedemptionRepository(),
            ),
        );

        self::factory(
            'cartPromotion',
            static fn (): CartPromotionInterface => new EvaluateCoupon(
                self::couponRepository(),
                service('clock'),
            ),
        );

        self::factory(
            'couponRedemptionRecorder',
            static fn (): CouponRedemptionRecorderInterface => new RecordCouponRedemption(
                self::couponRedemptionRepository(),
                self::couponRepository(),
                service('clock'),
            ),
        );

        self::factory(
            'createCoupon',
            static fn (): CreateCoupon => new CreateCoupon(
                self::couponRepository(),
                service('auditWriter'),
            ),
        );

        self::factory(
            'updateCoupon',
            static fn (): UpdateCoupon => new UpdateCoupon(
                self::couponRepository(),
                service('auditWriter'),
            ),
        );

        self::factory(
            'setCouponActive',
            static fn (): SetCouponActive => new SetCouponActive(
                self::couponRepository(),
                service('auditWriter'),
            ),
        );
    }

    // ----------------------------------------------------------------

    public static function couponRepository(bool $fresh = false): CouponRepositoryInterface
    {
        return self::resolve('couponRepository', CouponRepositoryInterface::class, $fresh);
    }

    public static function couponRedemptionRepository(bool $fresh = false): CouponRedemptionRepositoryInterface
    {
        return self::resolve('couponRedemptionRepository', CouponRedemptionRepositoryInterface::class, $fresh);
    }

    public static function couponQuery(bool $fresh = false): CouponQueryInterface
    {
        return self::resolve('couponQuery', CouponQueryInterface::class, $fresh);
    }

    public static function cartPromotion(bool $fresh = false): CartPromotionInterface
    {
        return self::resolve('cartPromotion', CartPromotionInterface::class, $fresh);
    }

    public static function couponRedemptionRecorder(bool $fresh = false): CouponRedemptionRecorderInterface
    {
        return self::resolve('couponRedemptionRecorder', CouponRedemptionRecorderInterface::class, $fresh);
    }

    public static function createCoupon(bool $fresh = true): CreateCoupon
    {
        return self::resolve('createCoupon', CreateCoupon::class, $fresh);
    }

    public static function updateCoupon(bool $fresh = true): UpdateCoupon
    {
        return self::resolve('updateCoupon', UpdateCoupon::class, $fresh);
    }

    public static function setCouponActive(bool $fresh = true): SetCouponActive
    {
        return self::resolve('setCouponActive', SetCouponActive::class, $fresh);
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
