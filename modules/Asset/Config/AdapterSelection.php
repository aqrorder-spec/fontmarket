<?php

declare(strict_types=1);

namespace Modules\Asset\Config;

use Modules\Asset\Infrastructure\Adapters\Scanning\ClamdAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;

/**
 * Env-driven adapter selection for the Asset module's swappable seams
 * (ADR-0022/ADR-0023; owner decisions 2026-12-22: AWS S3 storage +
 * ClamAV local antivirus scanning).
 *
 * Reads raw environment WITHOUT the CI4 env() helper (superglobals +
 * getenv) so it works at BOTH boot phases: the spark entry (before the
 * framework's common functions load — ERN-6's guard runs there) and
 * the web pre_system pass.
 *
 * Selection names (values, not secrets):
 *   - asset.storageAdapter: 'local' (default) | 's3'
 *     (s3 requires asset.s3.* — see S3SigV4Adapter; missing mandatory
 *     values throw StorageAdapterException = fail-closed)
 *   - asset.scanner: 'noop' (default) | 'clamd'
 *     (clamd requires a reachable clamd daemon — asset.clamd.*)
 */
final class AdapterSelection
{
    public const STORAGE_LOCAL = 'local';

    public const STORAGE_S3 = 's3';

    public const SCANNER_NOOP = 'noop';

    public const SCANNER_CLAMD = 'clamd';

    public static function storageAdapterClass(): string
    {
        return match (self::raw('asset.storageAdapter')) {
            self::STORAGE_S3 => S3SigV4Adapter::class,
            default => LocalFilesystemAdapter::class,
        };
    }

    public static function scannerClass(): string
    {
        return match (self::raw('asset.scanner')) {
            self::SCANNER_CLAMD => ClamdAssetScanner::class,
            default => NoopAssetScanner::class,
        };
    }

    /** Non-secret selection name for logging/introspection ('local'/'s3'...). */
    public static function storageSelection(): string
    {
        return self::raw('asset.storageAdapter') === self::STORAGE_S3 ? self::STORAGE_S3 : self::STORAGE_LOCAL;
    }

    /** Non-secret selection name for logging/introspection ('noop'/'clamd'). */
    public static function scannerSelection(): string
    {
        return self::raw('asset.scanner') === self::SCANNER_CLAMD ? self::SCANNER_CLAMD : self::SCANNER_NOOP;
    }

    /**
     * Raw environment resolution mirroring CI4 Boot defineEnvironment
     * precedence: DotEnv-filled superglobals first, then the process
     * environment.
     */
    private static function raw(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null) {
            return '';
        }

        return strtolower(trim((string) $value));
    }
}
