<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Analytics;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the admin analytics dashboard (ANA-004; feature
 * lane): the session filter redirects guests to login; buyers (no
 * ANALYTICS_READ) receive the 403 denied state; admins see the dashboard
 * with its empty states on a fresh table.
 *
 * Route contract: GET /admin/analytics is declared in
 * modules/Analytics/Config/Routes.php; the central aggregator
 * (app/Config/Routes.php module list) must include the Analytics module —
 * kernel wiring (Search's routes file documents the same contract).
 *
 * Shield API usage (UserModel/User entity/addGroup/login) follows the
 * documented Shield 1.2 public API — NEEDS_REVIEW at the owner install
 * gate per ADR-0014 (vendor not present in the authoring environment).
 *
 * @covers ANA-004
 */
final class AnalyticsAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Run all discoverable migrations once (Shield users/groups tables
     * for login) but never regress between tests; the analytics table is
     * ensured explicitly below (module migration discovery is an
     * aggregator concern).
     *
     * @var bool
     */
    protected $migrate = true;

    /**
     * @var bool
     */
    protected $migrateOnce = true;

    /**
     * @var bool
     */
    protected $refresh = false;

    /**
     * @var string|null
     */
    protected $namespace = null;

    private ?CreateAnalyticsTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateAnalyticsTables();
        $this->migration->up();
    }

    protected function tearDown(): void
    {
        if ($this->migration !== null) {
            $this->migration->down();
        }

        parent::tearDown();
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('admin/analytics')->assertRedirect();
    }

    public function testBuyerReceivesDeniedState(): void
    {
        $this->loginAs('buyer');

        $this->get('admin/analytics')
            ->assertStatus(403)
            ->assertSee('Permission denied');
    }

    public function testAdminSeesDashboardWithEmptyStates(): void
    {
        $this->loginAs('admin');

        $this->get('admin/analytics')
            ->assertStatus(200)
            ->assertSee('Analytics')
            ->assertSee('No analytics events recorded yet.');
    }

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login. Verify against the installed
     *       vendor at the owner gate; fixes are mechanical and local to
     *       this file.
     */
    private function loginAs(string $group): void
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth'); // Shield's auth() helper (no-op-safe if absent)

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        auth()->login($user);
    }
}
