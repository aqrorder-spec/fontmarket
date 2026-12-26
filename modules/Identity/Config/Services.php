<?php

declare(strict_types=1);

namespace Modules\Identity\Config;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\EmailSenderInterface;
use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;
use Common\Time\Clock;
use Modules\Identity\Application\Commands\GrantCreatorGroup;
use Modules\Identity\Application\Commands\RequestEmailVerification;
use Modules\Identity\Application\Commands\RequestPasswordReset;
use Modules\Identity\Application\Commands\ResetPassword;
use Modules\Identity\Application\Commands\VerifyEmail;
use Modules\Identity\Application\Queries\UserQuery;
use Modules\Identity\Application\RegisterUser;
use Modules\Identity\Application\UpdateProfile;
use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\MfaPolicy;
use Modules\Identity\Infrastructure\DatabaseProvider;
use Modules\Identity\Infrastructure\Models\IdentityTokenModel;
use Modules\Identity\Infrastructure\Models\UserProfileModel;
use Modules\Identity\Infrastructure\Repositories\DatabaseIdentityTokenRepository;
use Modules\Identity\Infrastructure\ShieldUserRepository;
use Modules\Identity\Infrastructure\UserProfileRepository;
use Throwable;

/**
 * Identity module service registration, invoked once at pre_system by
 * Config\Services::registerModules().
 *
 * Mirrors the app/Config/Services.php docblock rules: register() bodies
 * may only
 *   - register shared services/factories,
 *   - subscribe handlers on service('eventDispatcher'),
 *   - rebind Common\Contracts\* implementations.
 * Identity owns no cross-module contract implementation (outbox belongs
 * to Notification, audit to Admin — ADR-0011/ADR-0012), so no rebinding
 * happens here; Identity only CONSUMES those contracts through the shared
 * kernel services.
 */
final class Services
{
    /**
     * Module-local shared instance registry (BaseService-style).
     *
     * @var array<string, object>
     */
    private static array $shared = [];

    /**
     * Module bootstrap: registers domain-event subscriptions only — all
     * shared services are lazy factories resolved on first use.
     */
    public static function register(): void
    {
        service('eventDispatcher')->subscribe(
            'creator.application_approved',
            static function (DomainEvent $event): void {
                $payload   = $event->payload();
                $userId = (int) ($payload['user_id'] ?? 0);

                if ($userId <= 0) {
                    log_message('error', '[identity] creator.application_approved without user_id (dropped).');

                    return;
                }

                try {
                    // Lazily resolved command — the Creator module is not
                    // required for Identity's other services to load.
                    self::grantCreatorGroup()->handle($userId);
                } catch (Throwable $failure) {
                    // Never break the dispatching module; the group grant
                    // can be retried/reconciled (idempotent command).
                    log_message('error', '[identity] creator group grant failed for user#{id}: {msg}', [
                        'id'  => $userId,
                        'msg' => $failure->getMessage(),
                    ]);
                }
            },
        );
    }

    // --------------------------------------------------------------------
    // Module services (explicit factories; getShared-style resolution)
    // --------------------------------------------------------------------

    public static function shieldUserRepository($getShared = true): ShieldUserRepository
    {
        if ($getShared) {
            return static::sharedInstance('shieldUserRepository', static fn (): ShieldUserRepository => static::shieldUserRepository(false));
        }

        return new ShieldUserRepository();
    }

    public static function databaseProvider($getShared = true): DatabaseProvider
    {
        if ($getShared) {
            return static::sharedInstance('databaseProvider', static fn (): DatabaseProvider => static::databaseProvider(false));
        }

        return new DatabaseProvider();
    }

    public static function userProfileRepository($getShared = true): UserProfileRepositoryInterface
    {
        if ($getShared) {
            return static::sharedInstance('userProfileRepository', static fn (): UserProfileRepositoryInterface => static::userProfileRepository(false));
        }

        return new UserProfileRepository(new UserProfileModel());
    }

    /**
     * AUTH-002 token persistence (identity_tokens).
     */
    public static function identityTokenRepository($getShared = true): IdentityTokenRepositoryInterface
    {
        if ($getShared) {
            return static::sharedInstance('identityTokenRepository', static fn (): IdentityTokenRepositoryInterface => static::identityTokenRepository(false));
        }

        return new DatabaseIdentityTokenRepository(new IdentityTokenModel());
    }

    /**
     * AUTH-002 verification-email issue + delivery. ALWAYS FRESH by design:
     * the command binds service('emailSender') at construction, and the
     * feature lanes re-bind that kernel service per request (injectMock)
     * — caching here would freeze the first transport instance for the
     * whole phpunit process.
     */
    public static function requestEmailVerification(): RequestEmailVerification
    {
        return new RequestEmailVerification(
            static::shieldUserRepository(),
            static::userProfileRepository(),
            static::identityTokenRepository(),
            static::emailSender(),
            static::auditWriter(),
            static::clock(),
        );
    }

    /**
     * AUTH-002 token consumption (always fresh — see the note above).
     * The DatabaseProvider seam backs the FM-ST-15 serialized
     * claim+sweep+profile+audit transaction.
     */
    public static function verifyEmail(): VerifyEmail
    {
        return new VerifyEmail(
            static::identityTokenRepository(),
            static::userProfileRepository(),
            static::databaseProvider(),
            static::auditWriter(),
            static::clock(),
        );
    }

    /**
     * AUTH-002 reset link issue + delivery (always fresh — see the note
     * on requestEmailVerification()).
     */
    public static function requestPasswordReset(): RequestPasswordReset
    {
        return new RequestPasswordReset(
            static::shieldUserRepository(),
            static::identityTokenRepository(),
            static::emailSender(),
            static::auditWriter(),
            static::clock(),
        );
    }

    /**
     * AUTH-002 password change behind a valid token (always fresh — see the
     * note on requestEmailVerification()). The DatabaseProvider seam backs
     * the FM-ST-03 serialized claim+change+sweep transaction.
     */
    public static function resetPassword(): ResetPassword
    {
        return new ResetPassword(
            static::shieldUserRepository(),
            static::identityTokenRepository(),
            static::databaseProvider(),
            static::auditWriter(),
            static::clock(),
        );
    }

    /**
     * Registration use case (AUTH-001). Consumes the shared-kernel outbox,
     * audit and clock services.
     */
    public static function registerUser($getShared = true): RegisterUser
    {
        if ($getShared) {
            return static::sharedInstance('registerUser', static fn (): RegisterUser => static::registerUser(false));
        }

        return new RegisterUser(
            static::shieldUserRepository(),
            static::userProfileRepository(),
            static::databaseProvider(),
            static::outbox(),
            static::auditWriter(),
            static::clock(),
        );
    }

    public static function updateProfile($getShared = true): UpdateProfile
    {
        if ($getShared) {
            return static::sharedInstance('updateProfile', static fn (): UpdateProfile => static::updateProfile(false));
        }

        return new UpdateProfile(
            static::userProfileRepository(),
            static::auditWriter(),
        );
    }

    /**
     * Cross-module read contract (PRD §8.3) — other modules resolve this
     * service by name.
     */
    public static function userQuery($getShared = true): UserQuery
    {
        if ($getShared) {
            return static::sharedInstance('userQuery', static fn (): UserQuery => static::userQuery(false));
        }

        return new UserQuery(static::shieldUserRepository());
    }

    /**
     * Cross-module command backing the creator.application_approved
     * subscription (permission-matrix "Role assignment").
     */
    public static function grantCreatorGroup($getShared = true): GrantCreatorGroup
    {
        if ($getShared) {
            return static::sharedInstance('grantCreatorGroup', static fn (): GrantCreatorGroup => static::grantCreatorGroup(false));
        }

        return new GrantCreatorGroup(
            static::shieldUserRepository(),
            static::auditWriter(),
        );
    }

    /**
     * AUTH-006 policy seam (Shield has no MFA; mechanism TBD — see the
     * policy class docblock). Required groups come from the environment
     * only (dotted env key, same style as app.siteName in the layout);
     * default: empty → nothing enforced.
     */
    public static function mfaPolicy($getShared = true): MfaPolicy
    {
        if ($getShared) {
            return static::sharedInstance('mfaPolicy', static fn (): MfaPolicy => static::mfaPolicy(false));
        }

        $groups = (string) env('identity.mfaRequiredGroups', '');

        return MfaPolicy::fromGroups(array_filter(array_map('trim', explode(',', $groups))));
    }

    // --------------------------------------------------------------------
    // Shared-kernel pass-throughs (kept explicit so this file's imports
    // document every cross-module contract the module consumes)
    // --------------------------------------------------------------------

    private static function outbox(): OutboxInterface
    {
        return service('outbox');
    }

    private static function auditWriter(): AuditWriterInterface
    {
        return service('auditWriter');
    }

    private static function clock(): Clock
    {
        return service('clock');
    }

    /**
     * Kernel email transport seam (Common\Contracts\EmailSenderInterface;
     * consumed by the AUTH-002 security-email commands).
     */
    private static function emailSender(): EmailSenderInterface
    {
        $sender = service('emailSender');

        if (! $sender instanceof EmailSenderInterface) {
            throw new \RuntimeException('Kernel emailSender service is unavailable.');
        }

        return $sender;
    }

    /**
     * @template T of object
     *
     * @param callable(): T $factory
     *
     * @return T
     */
    private static function sharedInstance(string $name, callable $factory): object
    {
        if (! isset(self::$shared[$name])) {
            self::$shared[$name] = $factory();
        }

        return self::$shared[$name];
    }
}
