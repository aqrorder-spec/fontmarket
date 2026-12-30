<?php

declare(strict_types=1);

namespace Common\Boot;

use Modules\Asset\Config\Services as AssetServices;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Payment\Config\PaymentRules;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;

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
 * ADR-0027 (audit PAY-004): the PAYMENT posture is a separate, HARDER
 * gate. A provider resolving to the deterministic fake adapter under
 * production is a NON-acknowledgable violation — the ACK env covers
 * storage/scanner deferrals only, never money movement (a forged
 * payment_succeeded webhook with the public dev-secret HMAC would
 * settle real money). Boot fails closed unconditionally.
 *
 * Invoked at BOTH entry points (CI 4.7's pre_system event fires only
 * on the web path — bootSpark never calls CodeIgniter::run): the web
 * pre_system listener in app/Config/Events.php, and the repo `spark`
 * entry, where the environment is resolved exactly the way Boot's
 * defineEnvironment() resolves it.
 *
 * @covers STR-003 STR-006 (production posture gate) + ADR-0027 PAY-004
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

        // ADR-0027 (audit PAY-004): money-critical, NON-acknowledgable
        // payment posture — checked FIRST and unconditionally.
        $paymentViolations = $this->paymentViolations();

        if ($paymentViolations !== []) {
            throw new \RuntimeException(
                'FONTMARKET production posture gate (ERN-6): refusing to boot with a money-unsafe payment posture — '
                . implode('; ', $paymentViolations)
                . '. ' . self::ACK_ENV . ' does NOT cover payment-posture violations (ADR-0027).',
            );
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

        // AST-DC-05 (batch C): the env-selected S3 adapter over PLAINTEXT
        // HTTP is a deferrable storage-posture violation — never silent.
        // The useHttp flag exists for LOCAL S3-compatible gateways
        // (LocalStack/MinIO per ADR-0022); under production it must be
        // unset and the bucket served over HTTPS.
        if ($envStorage === S3SigV4Adapter::class && $this->useHttpConfigured()) {
            $violations[] = sprintf(
                'S3 transport configured for PLAINTEXT HTTP (asset.s3.useHttp) — SigV4-signed requests carry credentials over http://; unset useHttp and serve the bucket over HTTPS (the flag is for local S3-compatible gateways only, ADR-0022)',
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

        // PM-RIDER-01 (PM-AUD-05 PM5-CRE-04d, 2026-12-30): payout data at
        // rest depends on the encryption key; an empty `encryption.key` under
        // production surfaces only at the FIRST payout save (a fail-closed
        // 500) — the guard surfaces it at BOOT instead (the ACK-able
        // deferral family: the owner acknowledges payouts stay fail-closed
        // until the key is set).
        if ($this->encryptionKeyEmpty()) {
            $violations[] = 'encryption.key is empty — creator payout data at rest cannot be encrypted and the first payout save fails closed (CRT-005); set the key before serving production traffic';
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

    /**
     * AST-DC-05: truthy asset.s3.useHttp resolution (same value set the
     * adapter's fromEnvironment() reads — 1/true/yes/on).
     */
    private function useHttpConfigured(): bool
    {
        $value = strtolower(trim((string) env('asset.s3.useHttp', '')));

        return $value === '1' || $value === 'true' || $value === 'yes' || $value === 'on';
    }

    /**
     * ADR-0027 payment-posture violations (audit PAY-004). Raw,
     * non-throwing resolution — this guard renders the fail-closed
     * message itself.
     *
     * @return list<string>
     */
    private function paymentViolations(): array
    {
        $provider = PaymentRules::providerRaw();

        if ($provider !== FakePaymentGateway::PROVIDER_ID) {
            return [];
        }

        return [
            sprintf(
                "payment provider resolves to the deterministic FAKE adapter ('%s') — payment.provider is unset or 'fake', and the fake webhook secret defaults to the public 'dev-secret': a forged payment_succeeded webhook would carry a valid HMAC and settle real money; bind a real provider (ADR-0021: paypal) via payment.provider",
                $provider,
            ),
        ];
    }

    /**
     * PM5-CRE-04d: raw (pre-framework-safe) encryption key resolution —
     * empty/missing means the payout ciphertext key is unset. Mirrors
     * acknowledged()'s resolution order on purpose (the guard also runs
     * from the spark entry before the framework's common functions load).
     *
     * @return bool true when the key is absent or empty
     */
    private function encryptionKeyEmpty(): bool
    {
        $key = $_ENV['encryption.key'] ?? $_SERVER['encryption.key'] ?? getenv('encryption.key');

        return $key === false || $key === null || $key === '';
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
     * Boot-time environment resolution: delegated to PaymentRules' raw
     * mirror of CodeIgniter\Boot defineEnvironment() precedence (one
     * shared resolution across the guard, routes and adapters).
     */
    private static function bootEnvironment(): string
    {
        return PaymentRules::bootEnvironment();
    }
}
