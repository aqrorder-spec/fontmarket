<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use CodeIgniter\Router\RouteCollection;
use Tests\Support\TestCase;

/**
 * ADR-0027 (audit PAY-007): the fake-provider sandbox surface
 * (GET /webhooks/fake/pay-sandbox + POST trigger) is registered ONLY
 * outside production — under production the collection must not carry
 * the sandbox routes at all (404), while the REAL provider webhook
 * surface (POST /webhooks/payments/{provider}) stays registered in
 * every environment.
 *
 * The module route file is re-required into fresh RouteCollection
 * instances per case, mirroring how the central aggregator
 * (app/Config/Routes.php) requires module route files with $routes in
 * scope — environment resolution is raw (no CI4 env() helper) so the
 * check is flippable per test.
 *
 * @covers PAY-002 PAY-007 (ADR-0027 sandbox route gating)
 */
final class PaymentRoutesGatingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['CI_ENVIRONMENT'] = 'testing';
        $_SERVER['CI_ENVIRONMENT'] = 'testing';
        putenv('CI_ENVIRONMENT=testing');
    }

    protected function tearDown(): void
    {
        $_ENV['CI_ENVIRONMENT'] = 'testing';
        $_SERVER['CI_ENVIRONMENT'] = 'testing';
        putenv('CI_ENVIRONMENT=testing');

        parent::tearDown();
    }

    public function testSandboxRoutesAbsentUnderProduction(): void
    {
        $_ENV['CI_ENVIRONMENT'] = 'production';
        $_SERVER['CI_ENVIRONMENT'] = 'production';
        putenv('CI_ENVIRONMENT=production');

        $collection = self::freshCollection();

        foreach (array_keys($collection->getRoutes('GET')) + array_keys($collection->getRoutes('POST')) as $route) {
            self::assertStringNotContainsString('webhooks/fake', (string) $route, 'Sandbox surface must not be registered under production (ADR-0027).');
        }

        self::assertWebhookSurfaceRegistered($collection);
    }

    public function testSandboxRoutesPresentOutsideProduction(): void
    {
        $_ENV['CI_ENVIRONMENT'] = 'testing';
        $_SERVER['CI_ENVIRONMENT'] = 'testing';
        putenv('CI_ENVIRONMENT=testing');

        $collection = self::freshCollection();

        self::assertContains('webhooks/fake/pay-sandbox', array_keys($collection->getRoutes('GET')));
        self::assertContains('webhooks/fake/pay-sandbox-trigger', array_keys($collection->getRoutes('POST')));
        self::assertWebhookSurfaceRegistered($collection);
    }

    /**
     * The REAL provider webhook entry (signature-verified by the
     * adapter) must never be environment-gated.
     */
    private static function assertWebhookSurfaceRegistered(RouteCollection $collection): void
    {
        self::assertContains('webhooks/payments/([^/]+)', array_keys($collection->getRoutes('POST')));
    }

    /**
     * A fresh collection with the Payment module routes file required
     * into scope, exactly like the central aggregator does.
     */
    private static function freshCollection(): RouteCollection
    {
        $collection = new RouteCollection(service('locator'), new \Config\Modules(), new \Config\Routing());

        (static function () use ($collection): void {
            $routes = $collection;
            require ROOTPATH . 'modules/Payment/Config/Routes.php';
        })();

        return $collection;
    }
}
