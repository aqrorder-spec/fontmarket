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
 * @covers STR-003 STR-006 (production posture gate)
 */
final class ProductionPostureGuardTest extends TestCase
{
    private ProductionPostureGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guard = new ProductionPostureGuard();

        self::clearAckEnv();
    }

    protected function tearDown(): void
    {
        self::clearAckEnv();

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

        putenv(ProductionPostureGuard::ACK_ENV . '=1');
        $_SERVER[ProductionPostureGuard::ACK_ENV] = '1';

        $violations = $this->guard->assert('production');

        self::assertCount(2, $violations, 'Acknowledged deferral returns the violations for loud logging.');
        self::assertStringContainsString('local filesystem', $violations[0]);
        self::assertStringContainsString('no-op engine', $violations[1]);
    }

    public function testProductionWithSafeBindingsPasses(): void
    {
        AssetServices::register();
        AssetServices::bind(StorageAdapterInterface::class, FakeStorageAdapter::class);
        AssetServices::bind(AssetScannerInterface::class, FakeRejectingScanner::class);

        self::assertSame([], $this->guard->assert('production'));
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
}
