<?php

declare(strict_types=1);

namespace Modules\License\Config;

use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;

/**
 * License module service registration (LIC-001).
 *
 * register() is invoked once at pre_system by Config\Services::registerModules()
 * and may only share services through this own BaseService-style registry —
 * nothing else: no route side effects, no eager database connections, no
 * event subscriptions in this branch (LIC-002..006 flows arrive with parts
 * 2 and 3).
 *
 * @covers LIC-001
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
    }

    public static function licenseTemplateRepository(bool $fresh = false): LicenseTemplateRepositoryInterface
    {
        return self::resolve('licenseTemplateRepository', LicenseTemplateRepositoryInterface::class, $fresh);
    }

    public static function licenseOptionQuery(bool $fresh = false): LicenseOptionQueryInterface
    {
        return self::resolve('licenseOptionQuery', LicenseOptionQueryInterface::class, $fresh);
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
