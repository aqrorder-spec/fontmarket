<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Notification;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the admin notification template surface (PRD §6.13;
 * feature lane): session gating and the NOTIFICATION_TEMPLATES_MANAGE
 * permission gate (guests → login redirect; buyers → 403 denied state).
 *
 * Shield API usage (UserModel/User entity/addGroup/login) follows the
 * documented Shield 1.2 public API — NEEDS_REVIEW at the owner install gate
 * per ADR-0014 (vendor not present in the authoring environment; mirrors the
 * License module's feature test helpers).
 *
 * @covers \Modules\Notification\Presentation\Admin\TemplatesController
 */
final class TemplateAdminAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Run all discoverable migrations once (Shield users/groups tables for
     * login) but never regress between tests. The Notification migration runs
     * explicitly below (module migration discovery is an aggregator concern).
     */
    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private ?CreateNotificationTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateNotificationTables();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('notification_attempts')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()) — dropping the
        // tables here stranded every later lane (missing-table cascades).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testGuestListIsRedirectedToLogin(): void
    {
        $this->get('admin/notifications/templates')->assertRedirect();
    }

    public function testGuestUpsertIsRedirectedToLogin(): void
    {
        $this->post('admin/notifications/templates', $this->withCsrf([]))->assertRedirect();
    }

    public function testBuyerListReceivesDeniedState(): void
    {
        $this->loginAs('buyer');

        $response = $this->get('admin/notifications/templates');
            $response->assertStatus(403);
            $response->assertSee('Permission denied');
    }

    public function testBuyerUpsertIsForbidden(): void
    {
        $this->loginAs('buyer');

        $this->post('admin/notifications/templates', $this->withCsrf([
            'template_key' => 'email.order_receipt',
            'name'         => 'Unauthorized template',
            'subject'      => 'Unauthorized subject',
            'body_html'    => '<p>no</p>',
        ]))->assertStatus(403);

        // Nothing was written through the denied path.
        $this->assertSame(0, db()->table('notification_templates')->countAll());
    }

    public function testAdminListShowsTemplateSurface(): void
    {
        $this->loginAs('admin');

        $response = $this->get('admin/notifications/templates');
            $response->assertStatus(200);
            $response->assertSee('Notification templates');
    }

    public function testAdminUpsertPersistsTemplateAndRedirects(): void
    {
        $this->loginAs('admin');

        $this->post('admin/notifications/templates', $this->withCsrf([
            'template_key' => 'email.feature_test',
            'name'         => 'Feature test template',
            'subject'      => 'Subject {order_id}',
            'body_html'    => '<p>Body {order_id}</p>',
            'is_active'    => '1',
        ]))->assertRedirect();

        $row = db()->table('notification_templates')
            ->where('template_key', 'email.feature_test')
            ->get()
            ->getRowArray();

        $this->assertNotNull($row, 'upsert must persist a template version row');
        $this->assertSame(1, (int) $row['version']);
        $this->assertSame('1', (string) $row['is_active']);
        $this->assertSame('Subject {order_id}', $row['subject']);
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * CSRF token for POSTing through the global csrf filter.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login. Verify against the installed
     *       vendor at the owner gate; fixes are mechanical and local to
     *       this file (mirrors the License module's feature-test helper).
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

        $this->loginShieldUser($user);
    }
}
