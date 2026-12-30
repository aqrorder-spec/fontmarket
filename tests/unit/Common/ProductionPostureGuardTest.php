<?php

declare(strict_types=1);

namespace Tests\Unit\Common;

use Common\Boot\ProductionPostureGuard;
use Modules\Asset\Config\Services as AssetServices;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Tests\Support\Asset\FakeRejectingScanner;
use Tests\Support\Delivery\FakeStorageAdapter;
use Tests\Support\TestCase;

/**
 * ERN-6 unit gate (external audit P1-3): the production posture guard
 * fails closed — under 'production' the MVP-safe Asset adapter defaults
 * (local-filesystem storage / no-op scanner) refuse to boot UNLESS the
 * owner acknowledges the deferral via FONTMARKET_ACK_UNSAFE_POSTURE=1;
 * non-production environments and safe bindings pass untouched.
 *
 * ADR-0027 (audit PAY-004): the payment posture is a SEPARATE, harder
 * gate — a provider resolving to the deterministic fake adapter under
 * production is NON-acknowledgable (money-critical: the ACK env covers
 * storage/scanner deferrals only). Existing deferral tests pin a real
 * provider (payment.provider=paypal) to keep isolating the storage/scanner
 * semantics; the dedicated payment tests below cover the new dimension.
 *
 * @covers STR-003 STR-006 (production posture gate) + ADR-0027 PAY-004
 */
final class ProductionPostureGuardTest extends TestCase
{
    private ProductionPostureGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guard = new ProductionPostureGuard();

        self::clearAckEnv();
        self::setProvider('paypal'); // isolate storage/scanner semantics (ADR-0027)

        // PM-RIDER-01 (PM5-CRE-04d): stage a SET encryption key — the same
        // isolation discipline for the new posture dimension (lanes that
        // exercise the EMPTY-key arm unset it themselves).
        putenv('encryption.key=pm7-rider-guard-lane-key');
        $_ENV['encryption.key']    = 'pm7-rider-guard-lane-key';
        $_SERVER['encryption.key'] = 'pm7-rider-guard-lane-key';
    }

    protected function tearDown(): void
    {
        self::clearAckEnv();
        self::clearProviderEnv();

        putenv('encryption.key');
        unset($_ENV['encryption.key'], $_SERVER['encryption.key']);

        // Restore the module's default bindings + clear shared instances.
        AssetServices::register();
        AssetServices::reset();

        parent::tearDown();
    }

    public function testNonProductionEnvironmentsPassWithoutInspection(): void
    {
        AssetServices::register(); // unsafe defaults bound

        foreach (['development', 'testing', 'staging'] as $environment) {
            self::assertSame([], $this->guard->assert($environment));
        }
    }

    public function testProductionWithUnsafeDefaultsFailsClosed(): void
    {
        AssetServices::register(); // LocalFilesystemAdapter + NoopAssetScanner bound

        try {
            $this->guard->assert('production');
            self::fail('The guard must refuse to boot production on unsafe defaults.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('production posture gate (ERN-6)', $exception->getMessage());
            self::assertStringContainsString('local filesystem', $exception->getMessage());
            self::assertStringContainsString('no-op engine', $exception->getMessage());
            self::assertStringContainsString(ProductionPostureGuard::ACK_ENV, $exception->getMessage());
        }
    }

    public function testProductionWithAcknowledgedDeferralBootsLoudly(): void
    {
        AssetServices::register();

        // PM5-CRE-04d: unset the key so the lane observes the FULL deferral
        // family (storage, scanner, encryption key).
        putenv('encryption.key');
        unset($_ENV['encryption.key'], $_SERVER['encryption.key']);

        putenv(ProductionPostureGuard::ACK_ENV . '=1');
        $_SERVER[ProductionPostureGuard::ACK_ENV] = '1';

        $violations = $this->guard->assert('production');

        self::assertCount(3, $violations, 'Acknowledged deferral returns the violations for loud logging (storage, scanner, and the PM5-CRE-04d encryption key).');
        self::assertStringContainsString('local filesystem', $violations[0]);
        self::assertStringContainsString('no-op engine', $violations[1]);
        self::assertStringContainsString('encryption.key', $violations[2], 'The empty encryption key is a third ACK-able deferral (payout data at rest).');
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 PM5-CRE-04d): an EMPTY encryption key under
     * production is a boot-time refusal — the payout ciphertext key must
     * not surface for the first time at the first payout save (a
     * fail-closed 500).
     */
    public function testProductionWithAnEmptyEncryptionKeyFailsClosed(): void
    {
        AssetServices::register(); // unsafe adapters (the family the lane isolates from)

        putenv('encryption.key');
        unset($_ENV['encryption.key'], $_SERVER['encryption.key']);

        try {
            $this->guard->assert('production');
            self::fail('The guard must refuse to boot production with an empty encryption key.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('production posture gate (ERN-6)', $exception->getMessage());
            self::assertStringContainsString('encryption.key is empty', $exception->getMessage());
            self::assertStringContainsString('CRT-005', $exception->getMessage());
        }
    }

    /**
     * PM-RIDER-01 (PM5-CRE-04d) — the other arm: with the key SET and the
     * adapters acknowledged-deferred, the deferral list carries exactly the
     * TWO adapter violations (the key dimension stays clean).
     */
    public function testAcknowledgedDeferralWithTheKeySetListsOnlyTheAdapterViolations(): void
    {
        AssetServices::register();

        putenv(ProductionPostureGuard::ACK_ENV . '=1');
        $_SERVER[ProductionPostureGuard::ACK_ENV] = '1';

        $violations = $this->guard->assert('production');

        self::assertCount(2, $violations, 'A set encryption key keeps the deferral family to the two adapter violations.');
    }

    /**
     * ADR-0027 / PAY-004: a fake payment provider under production is a
     * NON-acknowledgable violation — even with the unsafe-posture
     * acknowledgment set, the guard must refuse to boot.
     */
    public function testProductionWithFakePaymentProviderFailsClosedEvenWhenAcknowledged(): void
    {
        AssetServices::bind(StorageAdapterInterface::class, FakeStorageAdapter::class);
        AssetServices::bind(AssetScannerInterface::class, FakeRejectingScanner::class);
        self::setProvider('fake');

        putenv(ProductionPostureGuard::ACK_ENV . '=1');
        $_SERVER[ProductionPostureGuard::ACK_ENV] = '1';

        try {
            $this->guard->assert('production');
            self::fail('A fake payment provider must refuse to boot under production even when acknowledged (ADR-0027).');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('fake', $exception->getMessage());
            self::assertStringContainsString('payment', $exception->getMessage());
            self::assertStringContainsString(ProductionPostureGuard::ACK_ENV, $exception->getMessage());
            self::assertStringNotContainsString('local filesystem', $exception->getMessage(), 'Payment-posture violations are not lumped into the acknowledgable deferral set.');
        }
    }

    /**
     * ADR-0027 / PAY-004 (empty-provider variant): the posture check is
     * based on raw resolution — an unset provider defaults to 'fake' and
     * is reported as the same non-acknowledgable violation.
     */
    public function testProductionWithUnsetPaymentProviderFailsClosed(): void
    {
        AssetServices::bind(StorageAdapterInterface::class, FakeStorageAdapter::class);
        AssetServices::bind(AssetScannerInterface::class, FakeRejectingScanner::class);
        self::clearProviderEnv();

        try {
            $this->guard->assert('production');
            self::fail('An unset payment.provider resolves to the fake adapter and must refuse to boot under production (ADR-0027).');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('fake', $exception->getMessage());
        }
    }

    /**
     * ADR-0027: with a REAL provider bound, a safe storage/scanner
     * posture passes cleanly (no payment violation is invented).
     */
    public function testProductionWithRealPaymentProviderPassesWhenOtherPostureSafe(): void
    {
        AssetServices::bind(StorageAdapterInterface::class, FakeStorageAdapter::class);
        AssetServices::bind(AssetScannerInterface::class, FakeRejectingScanner::class);
        self::setProvider('paypal');

        self::assertSame([], $this->guard->assert('production'));
    }

    public function testProductionWithSafeBindingsPasses(): void
    {
        AssetServices::register();
        AssetServices::bind(StorageAdapterInterface::class, FakeStorageAdapter::class);
        AssetServices::bind(AssetScannerInterface::class, FakeRejectingScanner::class);

        self::assertSame([], $this->guard->assert('production'));
    }

    /**
     * Session-15 (ADR-0022/ADR-0023): env-selected REAL adapters
     * (asset.storageAdapter=s3 + asset.scanner=clamd) make the
     * production posture SAFE without the acknowledgment flag — the
     * spark-entry phase sees the env signal even before module
     * registration, and register() re-binds the real adapter classes.
     */
    // ----------------------------------------------------------------
    // AST-DC-05 (batch C): the plaintext S3 transport posture gate
    // ----------------------------------------------------------------

    public function testProductionWithS3OverPlaintextHttpIsAnUnacknowledgedViolation(): void
    {
        putenv('asset.storageAdapter=s3');
        putenv('asset.scanner=clamd');
        putenv('asset.s3.useHttp=1');
        $_SERVER['asset.storageAdapter'] = 's3';
        $_SERVER['asset.scanner'] = 'clamd';
        $_SERVER['asset.s3.useHttp'] = '1';

        try {
            AssetServices::register();

            try {
                $this->guard->assert('production');
                self::fail('A plaintext S3 transport posture must fail closed under production without acknowledgment.');
            } catch (\RuntimeException $refused) {
                self::assertStringContainsString('PLAINTEXT HTTP', $refused->getMessage());
                self::assertStringContainsString('asset.s3.useHttp', $refused->getMessage());
            }
        } finally {
            putenv('asset.storageAdapter');
            putenv('asset.scanner');
            putenv('asset.s3.useHttp');
            unset(
                $_SERVER['asset.storageAdapter'], $_ENV['asset.storageAdapter'],
                $_SERVER['asset.scanner'], $_ENV['asset.scanner'],
                $_SERVER['asset.s3.useHttp'], $_ENV['asset.s3.useHttp'],
            );
        }
    }

    public function testProductionWithS3OverPlaintextHttpIsAcknowledgeableButLoud(): void
    {
        putenv('asset.storageAdapter=s3');
        putenv('asset.scanner=clamd');
        putenv('asset.s3.useHttp=1');
        putenv(ProductionPostureGuard::ACK_ENV . '=1');
        $_SERVER['asset.storageAdapter'] = 's3';
        $_SERVER['asset.scanner'] = 'clamd';
        $_SERVER['asset.s3.useHttp'] = '1';
        $_SERVER[ProductionPostureGuard::ACK_ENV] = '1';

        try {
            AssetServices::register();

            $violations = $this->guard->assert('production');

            self::assertNotEmpty($violations, 'The plaintext posture is acknowledgeable but NEVER silent.');
            self::assertStringContainsString('PLAINTEXT HTTP', implode('; ', $violations));
        } finally {
            putenv('asset.storageAdapter');
            putenv('asset.scanner');
            putenv('asset.s3.useHttp');
            putenv(ProductionPostureGuard::ACK_ENV);
            unset(
                $_SERVER['asset.storageAdapter'], $_ENV['asset.storageAdapter'],
                $_SERVER['asset.scanner'], $_ENV['asset.scanner'],
                $_SERVER['asset.s3.useHttp'], $_ENV['asset.s3.useHttp'],
                $_SERVER[ProductionPostureGuard::ACK_ENV], $_ENV[ProductionPostureGuard::ACK_ENV],
            );
        }
    }

    public function testProductionWithS3OverHttpsKeepsThePostureClean(): void
    {
        putenv('asset.storageAdapter=s3');
        putenv('asset.scanner=clamd');
        // useHttp explicitly FALSE — the HTTPS posture stays violation-free.
        putenv('asset.s3.useHttp=0');
        $_SERVER['asset.storageAdapter'] = 's3';
        $_SERVER['asset.scanner'] = 'clamd';
        $_SERVER['asset.s3.useHttp'] = '0';

        try {
            AssetServices::register();

            self::assertSame([], $this->guard->assert('production'));
        } finally {
            putenv('asset.storageAdapter');
            putenv('asset.scanner');
            putenv('asset.s3.useHttp');
            unset(
                $_SERVER['asset.storageAdapter'], $_ENV['asset.storageAdapter'],
                $_SERVER['asset.scanner'], $_ENV['asset.scanner'],
                $_SERVER['asset.s3.useHttp'], $_ENV['asset.s3.useHttp'],
            );
        }
    }

    public function testProductionWithEnvSelectedRealAdaptersPasses(): void
    {
        putenv('asset.storageAdapter=s3');
        putenv('asset.scanner=clamd');
        $_SERVER['asset.storageAdapter'] = 's3';
        $_SERVER['asset.scanner'] = 'clamd';

        try {
            AssetServices::register();

            self::assertSame(
                \Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter::class,
                AssetServices::binding(StorageAdapterInterface::class),
            );
            self::assertSame(
                \Modules\Asset\Infrastructure\Adapters\Scanning\ClamdAssetScanner::class,
                AssetServices::binding(AssetScannerInterface::class),
            );

            self::assertSame([], $this->guard->assert('production'));
        } finally {
            putenv('asset.storageAdapter');
            putenv('asset.scanner');
            unset($_SERVER['asset.storageAdapter'], $_ENV['asset.storageAdapter'], $_SERVER['asset.scanner'], $_ENV['asset.scanner']);
        }
    }

    public function testAcknowledgmentValuesAreRecognized(): void
    {
        AssetServices::register();

        foreach (['1', 'true', 'yes', 'on'] as $ack) {
            putenv(ProductionPostureGuard::ACK_ENV . '=' . $ack);
            $_SERVER[ProductionPostureGuard::ACK_ENV] = $ack;

            self::assertNotSame([], $this->guard->assert('production'), sprintf('ack value "%s" must be honored.', $ack));
        }

        foreach (['0', 'false', 'off', '', 'maybe'] as $nonAck) {
            putenv(ProductionPostureGuard::ACK_ENV . '=' . $nonAck);
            $_SERVER[ProductionPostureGuard::ACK_ENV] = $nonAck;

            try {
                $this->guard->assert('production');
                self::fail(sprintf('ack value "%s" must NOT be honored.', $nonAck));
            } catch (\RuntimeException) {
                // expected: unacknowledged unsafe posture fails closed
            }
        }
    }

    private static function clearAckEnv(): void
    {
        putenv(ProductionPostureGuard::ACK_ENV);
        unset($_SERVER[ProductionPostureGuard::ACK_ENV], $_ENV[ProductionPostureGuard::ACK_ENV]);
    }

    private static function setProvider(string $provider): void
    {
        putenv('payment.provider=' . $provider);
        $_ENV['payment.provider'] = $provider;
        $_SERVER['payment.provider'] = $provider;
    }

    private static function clearProviderEnv(): void
    {
        putenv('payment.provider');
        unset($_ENV['payment.provider'], $_SERVER['payment.provider']);
    }
}
