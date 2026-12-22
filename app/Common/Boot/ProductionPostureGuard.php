<?php

declare(strict_types=1);

namespace Common\Boot;

use Modules\Asset\Config\Services as AssetServices;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * ERN-6 fail-closed production posture guard (external audit P1-3):
 * an unsafe storage/scanner posture must never ship SILENTLY.
 *
 * The Asset module's swappable seams ship with MVP-safe defaults —
 * local-filesystem storage (ADR-0007) and the no-op scanner (STR-006
 * plug point). Those defaults are fine for development/testing; under
 * CI_ENVIRONMENT=production the guard inspects the bound adapters and:
 *
 *   - safe bindings  -> boot proceeds (nothing to report);
 *   - unsafe bindings WITHOUT the explicit owner acknowledgment env
 *     FONTMARKET_ACK_UNSAFE_POSTURE=1 -> RuntimeException: boot fails
 *     closed ("explicit deferral" is the only way past the gate);
 *   - unsafe bindings WITH the acknowledgment -> boot proceeds and the
 *     deferral is logged loudly (never silent), with the violation
 *     descriptions returned to the caller.
 *
 * Invoked at BOTH entry points (CI 4.7's pre_system event fires only
 * on the web path — bootSpark never calls CodeIgniter::run): the web
 * pre_system listener in app/Config/Events.php, and the repo `spark`
 * entry, where the environment is resolved exactly the way Boot's
 * defineEnvironment() resolves it.
 *
 * @covers STR-003 STR-006 (production posture gate)
 */
final class ProductionPostureGuard
{
    /** Owner-signed acknowledgment of the deferred production posture. */
    public const ACK_ENV = 'FONTMARKET_ACK_UNSAFE_POSTURE';

    /**
     * Assert the runtime posture.
     *
     * @param string|null $environment boot environment ('production' gates; anything else passes). Null = resolve the way CI4 Boot defineEnvironment does.
     *
     * @return list<string> violation descriptions (empty when the posture is safe; non-empty under an acknowledged deferral)
     *
     * @throws \RuntimeException when an unsafe posture is bound under production WITHOUT the acknowledgment
     */
    public function assert(?string $environment = null): array
    {
        $environment ??= self::bootEnvironment();

        if ($environment !== 'production') {
            return [];
        }

        $violations = [];

        // Effective storage adapter: an env-selected REAL adapter
        // (asset.storageAdapter=s3, ADR-0022) overrides the bound class
        // at BOTH boot phases (the spark entry runs this guard BEFORE
        // module registration, so env selection is the boot-order-safe
        // signal; register() later re-binds the same class).
        $storage = AssetServices::binding(StorageAdapterInterface::class);

        $envStorage = \Modules\Asset\Config\AdapterSelection::storageAdapterClass();

        if ($envStorage !== LocalFilesystemAdapter::class) {
            $storage = $envStorage;
        }

        if ($storage === LocalFilesystemAdapter::class || $storage === null) {
            $violations[] = sprintf(
                'storage adapter bound to the local filesystem (%s) — production object storage (S3/SigV4, ADR-0007/ADR-0022) is not deployed',
                $storage ?? 'unset',
            );
        }

        // Effective scanner (asset.scanner=clamd, ADR-0023).
        $scanner = AssetServices::binding(AssetScannerInterface::class);

        $envScanner = \Modules\Asset\Config\AdapterSelection::scannerClass();

        if ($envScanner !== NoopAssetScanner::class) {
            $scanner = $envScanner;
        }

        if ($scanner === NoopAssetScanner::class || $scanner === null) {
            $violations[] = sprintf(
                'asset scanner bound to the no-op engine (%s) — bytes are NOT inspected; a real AV engine (clamd, ADR-0023) must be deployed at the STR-006 seam',
                $scanner ?? 'unset',
            );
        }

        if ($violations === []) {
            return [];
        }

        if ($this->acknowledged()) {
            $message = sprintf(
                'FONTMARKET production posture: DEFERRAL ACKNOWLEDGED via %s — unsafe adapters remain bound: %s',
                self::ACK_ENV,
                implode('; ', $violations),
            );

            // Both lanes write the deferral loudly; log_message only
            // exists after the framework's common functions load, so the
            // spark-entry path (pre-boot) falls back to error_log.
            if (function_exists('log_message')) {
                log_message('error', $message);
            } else {
                error_log($message);
            }

            return $violations;
        }

        throw new \RuntimeException(
            'FONTMARKET production posture gate (ERN-6): refusing to boot with unsafe adapters — '
            . implode('; ', $violations)
            . '. Bind production adapters (ADR-0007 S3 storage; STR-006 real scanner) or set '
            . self::ACK_ENV . '=1 to acknowledge the deferred posture explicitly.',
        );
    }

    private function acknowledged(): bool
    {
        // Direct superglobal/process resolution (NOT CI4's env() helper):
        // the guard also runs from the spark entry BEFORE the framework's
        // common functions are loaded.
        $value = $_ENV[self::ACK_ENV] ?? $_SERVER[self::ACK_ENV] ?? getenv(self::ACK_ENV);

        if ($value === false || $value === null || $value === '') {
            return false;
        }

        if (! is_string($value)) {
            return (bool) $value;
        }

        $normalized = strtolower($value);

        return $normalized === '1' || $normalized === 'true' || $normalized === 'yes' || $normalized === 'on';
    }

    /**
     * Boot-time environment resolution, mirroring CodeIgniter\Boot's
     * defineEnvironment() precedence: DotEnv-filled superglobals first
     * (the spark entry loads the project .env the same way), then the
     * process environment, defaulting to production.
     */
    private static function bootEnvironment(): string
    {
        $environment = $_ENV['CI_ENVIRONMENT'] ?? $_SERVER['CI_ENVIRONMENT'] ?? getenv('CI_ENVIRONMENT');

        if ($environment === false || $environment === null || $environment === '') {
            return 'production';
        }

        return (string) $environment;
    }
}
