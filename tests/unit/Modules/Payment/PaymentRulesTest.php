<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Config\PaymentRules;
use Tests\Support\TestCase;

/**
 * ADR-0027 (audit PAY-004): provider selection fails closed under
 * production — an empty/absent payment.provider must NEVER silently
 * resolve to the deterministic fake adapter there; outside production
 * the fake default stays for the development/testing lanes.
 *
 * @covers PAY-002 PAY-006 (ADR-0027 production posture)
 */
final class PaymentRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        self::clearProviderEnv();
    }

    protected function tearDown(): void
    {
        self::clearProviderEnv();
        // phpunit.xml pins CI_ENVIRONMENT=testing via <server>; restore the
        // same value through every raw-resolution channel so later tests in
        // this process never observe a flipped environment.
        self::setEnvironment('testing');

        parent::tearDown();
    }

    public function testFakeDefaultOutsideProduction(): void
    {
        self::setEnvironment('testing');
        self::clearProviderEnv();

        self::assertSame('fake', PaymentRules::provider());
        self::assertSame('fake', PaymentRules::providerRaw());
    }

    public function testExplicitProviderIsTrimmedAndLowercased(): void
    {
        self::setEnvironment('testing');
        self::setProvider('  PayPal ');

        self::assertSame('paypal', PaymentRules::provider());
        self::assertSame('paypal', PaymentRules::providerRaw());
    }

    public function testProductionWithEmptyProviderFailsClosed(): void
    {
        self::setEnvironment('production');
        self::clearProviderEnv();

        try {
            PaymentRules::provider();
            self::fail('An empty payment.provider must fail closed under production (ADR-0027).');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('payment.provider', $exception->getMessage());
            self::assertStringContainsString('production', $exception->getMessage());
        }
    }

    /**
     * The guard's reporting basis: raw resolution NEVER throws so the
     * posture guard can render the fake-provider violation in its own
     * fail-closed message.
     */
    public function testProviderRawNeverThrowsAndReportsTheFakeDefault(): void
    {
        self::setEnvironment('production');
        self::clearProviderEnv();

        self::assertSame('fake', PaymentRules::providerRaw());
    }

    public function testProductionWithExplicitProviderResolvesNormally(): void
    {
        self::setEnvironment('production');
        self::setProvider('paypal');

        self::assertSame('paypal', PaymentRules::provider());
        self::assertSame('paypal', PaymentRules::providerRaw());
    }

    private static function setProvider(string $provider): void
    {
        putenv('payment.provider=' . trim($provider));
        $_ENV['payment.provider'] = trim($provider);
        $_SERVER['payment.provider'] = trim($provider);
    }

    private static function clearProviderEnv(): void
    {
        putenv('payment.provider');
        unset($_ENV['payment.provider'], $_SERVER['payment.provider']);
    }

    private static function setEnvironment(string $environment): void
    {
        putenv('CI_ENVIRONMENT=' . $environment);
        $_ENV['CI_ENVIRONMENT'] = $environment;
        $_SERVER['CI_ENVIRONMENT'] = $environment;
    }
}
