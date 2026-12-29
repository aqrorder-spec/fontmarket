<?php

declare(strict_types=1);

namespace Tests\Feature\Common;

use Common\Authorization\ActorContext;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Settings\Config\Services as SettingsServices;
use Tests\Support\TestCase;

/**
 * Maintenance-mode feature lane (SET-001 wave 4; PRD §6.14 + §13.2
 * Marketplace.maintenanceMode): while the persisted setting is ON, the
 * shopping surfaces answer 503 with the maintenance page; the auth
 * surface stays reachable so the operator can log in and flip the mode
 * off; turning the setting off re-opens the storefront immediately.
 *
 * The setting is flipped through the REAL typed settings service (audit
 * + cache invalidation included); the filter reads the same seam.
 *
 * @covers SET-001 (maintenanceMode enforcement)
 */
final class MaintenanceModeFilterTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The module registrar is boot-once (pre_system); a standalone
        // phpunit invocation may not have booted every module yet (the
        // settings update path also needs the Admin module's audit
        // writer). Idempotent per CacheAsideInvalidationTest's pattern.
        \Config\Services::registerModules();
    }

    protected function tearDown(): void
    {
        // Leave the shared settings store in the off posture.
        try {
            SettingsServices::settingsService()->update(self::admin(), 'maintenanceMode', false, 'lane teardown');
        } catch (\Throwable $failure) {
            // The lane never depended on a persisted row in that case.
        }

        parent::tearDown();
    }

    public function testMaintenanceOnServesTheShoppingSurfacesAFriendly503AndKeepsAuthReachable(): void
    {
        SettingsServices::settingsService()->update(self::admin(), 'maintenanceMode', true, 'maintenance drill (lane)');

        $storefront = $this->get('catalog/products');
        $storefront->assertStatus(503);
        self::assertStringContainsString('Maintenance in progress', (string) $storefront->response()->getBody());

        $search = $this->get('search');
        $search->assertStatus(503);

        // STOREFRONT FM-ST-01: the root landing (now the catalog listing
        // route registered by the Catalog module) stays behind the same
        // maintenance gate — the '' URI pattern covers it.
        $root = $this->get('/');
        $root->assertStatus(503);
        self::assertStringContainsString('Maintenance in progress', (string) $root->response()->getBody());

        // The operator's way in stays up: auth renders normally.
        $auth = $this->get('auth/login');
        self::assertNotSame(503, $auth->response()->getStatusCode());
    }

    public function testMaintenanceOffLeavesTheStorefrontOpen(): void
    {
        SettingsServices::settingsService()->update(self::admin(), 'maintenanceMode', false, 'maintenance drill (lane)');

        $storefront = $this->get('catalog/products');
        self::assertNotSame(503, $storefront->response()->getStatusCode());

        // The root landing re-opens with the storefront (FM-ST-01).
        $root = $this->get('/');
        self::assertNotSame(503, $root->response()->getStatusCode());
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the settings update takes the
     * ACTOR CONTEXT — the lane stages the admin the service gate needs.
     */
    private static function admin(): ActorContext
    {
        return new ActorContext(
            1,
            'admin@example.test',
            ['admin'],
            [\Common\Authorization\Permissions::ADMIN_SETTINGS_MANAGE],
            'req_maintenance_lane',
        );
    }
}
