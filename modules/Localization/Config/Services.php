<?php

declare(strict_types=1);

namespace Modules\Localization\Config;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Modules\Localization\Application\Commands\RecordFxRateSnapshot;
use Modules\Localization\Application\Queries\ResolveFxRate;
use Modules\Localization\Domain\Contracts\FxRateSnapshotRepositoryInterface;
use Modules\Localization\Domain\Locale\LocaleFormatter;
use Modules\Localization\Domain\Locale\LocaleNegotiator;
use Modules\Localization\Infrastructure\Repositories\DatabaseFxRateSnapshotRepository;

/**
 * Localization module services (D06-BUILD-01, 2027-01-02; DEC-022/023
 * ratified; ADR-0043's USD-default posture).
 *
 * register() is invoked once at pre_system by app/Config/Services::
 * registerModules(). The module only EMITS
 * 'localization.fx_rate_snapshot_recorded' in this slice — no
 * inbound subscription exists yet, so register() registers nothing on
 * the dispatcher (the Catalog precedent for an emit-only module).
 *
 * The operator surface is the CLI (`spark localization:record-rate
 * --by=<operatorUserId>` — the outbox:replay recipe: RBAC-resolved
 * actor, audited, fail-closed); there is NO HTTP surface in this slice
 * — Routes.php carries the module's aggregator include with no route
 * (recorded, not silently dropped: the admin HTTP surface rides the
 * IDR-activation batch).
 */
final class Services
{
    /** @var array<string, mixed> */
    private static array $shared = [];

    public static function register(): void
    {
        // Emit-only module: no dispatcher subscriptions in this slice.
    }

    private static function shared(string $key, bool $getShared, callable $factory): mixed
    {
        if (! $getShared) {
            return $factory();
        }

        if (! array_key_exists($key, self::$shared)) {
            self::$shared[$key] = $factory();
        }

        return self::$shared[$key];
    }

    public static function fxRateSnapshotRepository(bool $getShared = true): FxRateSnapshotRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): FxRateSnapshotRepositoryInterface {
            return new DatabaseFxRateSnapshotRepository();
        });
    }

    public static function recordFxRateSnapshot(bool $getShared = true): RecordFxRateSnapshot
    {
        return self::shared(__FUNCTION__, $getShared, static function (): RecordFxRateSnapshot {
            return new RecordFxRateSnapshot(
                self::fxRateSnapshotRepository(),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
            );
        });
    }

    public static function resolveFxRate(bool $getShared = true): ResolveFxRate
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ResolveFxRate {
            return new ResolveFxRate(
                self::fxRateSnapshotRepository(),
                service('clock'),
            );
        });
    }

    public static function localeNegotiator(bool $getShared = true): LocaleNegotiator
    {
        return self::shared(__FUNCTION__, $getShared, static function (): LocaleNegotiator {
            return new LocaleNegotiator();
        });
    }

    public static function localeFormatter(bool $getShared = true): LocaleFormatter
    {
        return self::shared(__FUNCTION__, $getShared, static function (): LocaleFormatter {
            return new LocaleFormatter();
        });
    }
}
