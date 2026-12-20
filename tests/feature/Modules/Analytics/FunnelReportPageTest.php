<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Analytics;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use DateTimeImmutable;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Modules\Analytics\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the funnel report page (Phase-6 "Analytics funnel dan
 * report"; ANA-004; feature lane): the session filter redirects guests
 * to login; buyers (no ANALYTICS_READ) receive the 403 denied state;
 * admins see the report with rendered funnel rows over seeded analytics
 * rows, and the days parameter is clamped into [7, 90].
 *
 * Route contract: GET /admin/analytics/funnel is declared in
 * modules/Analytics/Config/Routes.php; the central aggregator
 * (app/Config/Routes.php module list) already includes the Analytics
 * module (kernel wiring, documented in the module's routes file).
 *
 * @covers ANA-004
 */
final class FunnelReportPageTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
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

        if (! \Tests\Support\Table::exists('analytics_events')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::clear('analytics_events');

        parent::tearDown();
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('admin/analytics/funnel')->assertRedirect();
    }

    public function testBuyerReceivesDeniedState(): void
    {
        $this->loginAs('buyer');

        $response = $this->get('admin/analytics/funnel');
        $response->assertStatus(403);
        $response->assertSee('Permission denied');
    }

    public function testAdminSeesReportWithSeededFunnelRows(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();

        $this->seedEvents($repository, 'catalog.product_viewed', 4);
        $this->seedEvents($repository, 'cart.item_added', 2);
        $this->seedEvents($repository, 'catalog.specimen_interacted', 1);

        $this->loginAs('admin');

        $response = $this->get('admin/analytics/funnel');
        $response->assertStatus(200);
        $response->assertSee('Funnel report');
        $response->assertSee('catalog.product_viewed');
        $response->assertSee('cart.item_added');
        $response->assertSee('delivery.download_succeeded');
        // Overall conversion: 0 fulfilled over 4 viewed = 0.00%.
        $response->assertSee('Overall conversion (entry → final step): 0.00%');
        // Engagement: 1 specimen interaction over 4 views = 25.00%.
        $response->assertSee('25.00%');
        // Daily series for the seeded step.
        $response->assertSee('Daily series per step');
    }

    public function testAdminSeesEmptyStatesOnFreshTable(): void
    {
        $this->loginAs('admin');

        $response = $this->get('admin/analytics/funnel');
        $response->assertStatus(200);
        $response->assertSee('Funnel report');
        $response->assertSee('No product views recorded yet (ratio undefined).');
        $response->assertSee('No analytics events recorded for the funnel steps yet.');
    }

    public function testDaysParameterIsClampedIntoBounds(): void
    {
        $this->loginAs('admin');

        $response = $this->get('admin/analytics/funnel', ['days' => '500']);
        $response->assertStatus(200);
        $response->assertSee('Rolling window: 90 days');

        $response = $this->get('admin/analytics/funnel', ['days' => '1']);
        $response->assertStatus(200);
        $response->assertSee('Rolling window: 7 days');

        $response = $this->get('admin/analytics/funnel', ['days' => 'not-a-number']);
        $response->assertStatus(200);
        $response->assertSee('Rolling window: 30 days');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function seedEvents(AnalyticsEventRepositoryInterface $repository, string $name, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $repository->insert(new AnalyticsEvent(
                null,
                $name,
                'Test',
                new DateTimeImmutable('2026-12-20 10:00:00'),
                null,
                null,
                ['seq' => $i],
                new DateTimeImmutable('2026-12-21 00:00:00'),
            ));
        }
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

        helper('auth');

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

        $this->loginShieldUser($user);
    }
}
