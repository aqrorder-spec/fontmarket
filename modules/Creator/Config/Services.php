<?php

declare(strict_types=1);

namespace Modules\Creator\Config;

use Modules\Creator\Application\Contracts\CreatorEligibilityQueryInterface;
use Modules\Creator\Application\Contracts\CreatorPublicProfileQueryInterface;
use Modules\Creator\Application\DecideApplication;
use Modules\Creator\Application\Queries\CreatorEligibilityQuery;
use Modules\Creator\Application\Queries\CreatorPublicProfileQuery;
use Modules\Creator\Application\SavePayoutProfile;
use Modules\Creator\Application\SubmitApplication;
use Modules\Creator\Application\UpdateStore;
use Modules\Creator\Domain\Contracts\CreatorApplicationRepositoryInterface;
use Modules\Creator\Domain\Contracts\CreatorPayoutProfileRepositoryInterface;
use Modules\Creator\Domain\Contracts\CreatorStoreRepositoryInterface;
use Modules\Creator\Infrastructure\IdentityCreatorGroupGranter;
use Modules\Creator\Infrastructure\Repositories\CreatorApplicationRepository;
use Modules\Creator\Infrastructure\Repositories\CreatorPayoutProfileRepository;
use Modules\Creator\Infrastructure\Repositories\CreatorStoreRepository;
use Modules\Creator\Infrastructure\ShieldCredentialVerifier;

/**
 * Module service registry (BaseService-style, module-local).
 *
 * register() is invoked once at pre_system by app/Config/Services::
 * registerModules(). The Creator module has NO inbound domain-event
 * subscriptions (RE-A-MAP §4.2 — Creator only EMITS
 * creator.application_submitted / creator.application_approved; Identity
 * subscribes to the approved event to grant the Shield group), so
 * register() subscribes nothing and only wires repository bindings.
 *
 * Services below resolve lazily (factories, shared by default) and are
 * reachable via `service('creatorApplicationRepository')` etc. — CI4
 * auto-discovers module Config/Services classes (Config\Modules 'services'
 * alias) — or directly through Modules\Creator\Config\Services::xxx().
 */
final class Services
{
    /**
     * Local repository bindings (interface => concrete). Tests may swap
     * bindings before resolving services.
     *
     * @var array<class-string, class-string>
     */
    private static array $bindings = [
        CreatorApplicationRepositoryInterface::class  => CreatorApplicationRepository::class,
        CreatorStoreRepositoryInterface::class        => CreatorStoreRepository::class,
        CreatorPayoutProfileRepositoryInterface::class => CreatorPayoutProfileRepository::class,
    ];

    /**
     * Shared instances keyed by factory method name.
     *
     * @var array<string, object>
     */
    private static array $instances = [];

    /**
     * Module registration entry point (app/Config/Services::
     * registerModules()). Creator has no inbound subscriptions, so this
     * only (re)asserts the default repository bindings — no side effects
     * on the event dispatcher, no outbox/audit rebinding (those are
     * cross-module contracts owned by Notification/Admin).
     */
    public static function register(): void
    {
        self::$bindings = [
            CreatorApplicationRepositoryInterface::class  => CreatorApplicationRepository::class,
            CreatorStoreRepositoryInterface::class        => CreatorStoreRepository::class,
            CreatorPayoutProfileRepositoryInterface::class => CreatorPayoutProfileRepository::class,
        ];
    }

    /**
     * Swap a repository binding (test seam).
     */
    public static function bind(string $interface, string $concrete): void
    {
        self::$bindings[$interface] = $concrete;
    }

    /**
     * Clear shared instances (test seam; avoids cross-test leakage of
     * request-scoped state such as the ActorContext).
     */
    public static function reset(): void
    {
        self::$instances = [];
    }

    // ------------------------------------------------------------------
    // Repositories
    // ------------------------------------------------------------------

    public static function creatorApplicationRepository(bool $getShared = true): CreatorApplicationRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreatorApplicationRepositoryInterface {
            $class = self::$bindings[CreatorApplicationRepositoryInterface::class];

            return new $class(service('clock'));
        });
    }

    public static function creatorStoreRepository(bool $getShared = true): CreatorStoreRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreatorStoreRepositoryInterface {
            $class = self::$bindings[CreatorStoreRepositoryInterface::class];

            return new $class();
        });
    }

    public static function creatorPayoutProfileRepository(bool $getShared = true): CreatorPayoutProfileRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreatorPayoutProfileRepositoryInterface {
            $class = self::$bindings[CreatorPayoutProfileRepositoryInterface::class];

            // Encrypter resolves lazily inside the repository (service('encrypter')).
            return new $class();
        });
    }

    // ------------------------------------------------------------------
    // Cross-module read contracts (PRD §8.3)
    // ------------------------------------------------------------------

    public static function creatorPublicProfileQuery(bool $getShared = true): CreatorPublicProfileQueryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreatorPublicProfileQueryInterface {
            return new CreatorPublicProfileQuery(
                self::creatorStoreRepository(),
            );
        });
    }

    public static function creatorEligibilityQuery(bool $getShared = true): CreatorEligibilityQueryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreatorEligibilityQueryInterface {
            return new CreatorEligibilityQuery(
                self::creatorApplicationRepository(),
            );
        });
    }

    // ------------------------------------------------------------------
    // Use cases (commands)
    // ------------------------------------------------------------------

    public static function submitApplication(bool $getShared = true): SubmitApplication
    {
        return self::shared(__FUNCTION__, $getShared, static function (): SubmitApplication {
            return new SubmitApplication(
                self::creatorApplicationRepository(),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
                service('capabilityGuard'), // MOM-04 (A-03 seller-side)
            );
        });
    }

    public static function decideApplication(bool $getShared = true): DecideApplication
    {
        return self::shared(__FUNCTION__, $getShared, static function (): DecideApplication {
            return new DecideApplication(
                self::creatorApplicationRepository(),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
                new IdentityCreatorGroupGranter(),
                service('capabilityGuard'), // MOM-03 exemplar (SSOT §7.3)
            );
        });
    }

    public static function updateStore(bool $getShared = true): UpdateStore
    {
        return self::shared(__FUNCTION__, $getShared, static function (): UpdateStore {
            return new UpdateStore(
                self::creatorStoreRepository(),
                service('auditWriter'),
            );
        });
    }

    public static function savePayoutProfile(bool $getShared = true): SavePayoutProfile
    {
        return self::shared(__FUNCTION__, $getShared, static function (): SavePayoutProfile {
            return new SavePayoutProfile(
                self::creatorPayoutProfileRepository(),
                service('auditWriter'),
                // PM-RIDER-01 (PM5-CRE-04c): the payout save re-authenticates
                // through the Identity Shield seam (the password credential —
                // the only implemented one; MFA stays owner-side OPEN, the
                // port stays swappable).
                new ShieldCredentialVerifier(),
            );
        });
    }

    // ------------------------------------------------------------------

    /**
     * @template T of object
     *
     * @param callable(): T $factory
     *
     * @return T
     */
    private static function shared(string $key, bool $getShared, callable $factory): object
    {
        if (! $getShared) {
            return $factory();
        }

        return self::$instances[$key] ??= $factory();
    }
}
