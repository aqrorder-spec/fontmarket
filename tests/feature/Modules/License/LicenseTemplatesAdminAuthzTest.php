<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\License;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\License\Database\Migrations\CreateLicenseTemplates;
use Modules\License\Domain\Entities\LicenseTemplate;
use Modules\License\Domain\ValueObjects\UsageLimit;
use Modules\License\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the admin license template surface (LIC-001; feature
 * lane): session gating, admin-only permission (403 denied state for
 * non-admins), validation errors re-rendered, and the active-only default
 * listing filter.
 *
 * Shield API usage (UserModel/User entity/addGroup/login) follows the
 * documented Shield 1.2 public API — NEEDS_REVIEW at the owner install gate
 * per ADR-0014 (vendor not present in the authoring environment).
 *
 * @covers LIC-001
 */
final class LicenseTemplatesAdminAuthzTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Run all discoverable migrations once (Shield users/groups tables for
     * login) but never regress between tests. The license migration runs
     * explicitly below (module migration discovery is an aggregator concern).
     */
    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private ?CreateLicenseTemplates $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateLicenseTemplates();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('license_templates')) {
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
        $this->get('admin/licenses')->assertRedirect();
    }

    public function testGuestStoreIsRedirectedToLogin(): void
    {
        $this->post('admin/licenses/store', $this->withCsrf([]))->assertRedirect();
    }

    public function testNonAdminListReceivesDeniedState(): void
    {
        $this->loginAs('buyer');

        $response = $this->get('admin/licenses');
        $response->assertStatus(403);
        $response->assertSee('Permission denied');
    }

    public function testNonAdminStoreIsForbidden(): void
    {
        $this->loginAs('buyer');

        $response = $this->post('admin/licenses/store', $this->withCsrf([
            'name'   => 'Unauthorized template',
            'slug'   => 'unauthorized-template',
        ]));
        $response->assertStatus(403);
    }

    public function testAdminStoreWithEmptyInputRendersValidationErrors(): void
    {
        $this->loginAs('admin');

        $response = $this->post('admin/licenses/store', $this->withCsrf([
            'name'        => '',
            'slug'        => '',
            'description' => '',
        ]));
        $response->assertStatus(200);
        $response->assertSee('fm-form__error');
        $response->assertSee('Name');
    }

    public function testAdminStorePersistsTemplateAndRedirects(): void
    {
        $this->loginAs('admin');

        $this->post('admin/licenses/store', $this->withCsrf([
            'name'          => 'Feature test template',
            'slug'          => 'feature-test-template',
            'description'   => 'Created through the admin form',
            'desktop_limit' => '5',
            'is_active'     => '1',
        ]))->assertRedirect();

        $repository = DatabaseProvider::licenseTemplateRepository();

        $template = $repository->findByName('Feature test template');

        $this->assertNotNull($template);
        $this->assertTrue($template->isActive);
        $this->assertSame(5, $template->usageLimitByKind('desktop')?->limit);
    }

    public function testAdminListShowsActiveTemplatesOnlyByDefault(): void
    {
        $this->loginAs('admin');

        $this->seedTemplate('Feature active template', 'feature-active-template', true);
        $this->seedTemplate('Feature inactive template', 'feature-inactive-template', false);

        $default = $this->get('admin/licenses');

        $default->assertStatus(200);
        $default->assertSee('Feature active template');
        $default->assertDontSee('Feature inactive template');

        $all = $this->get('admin/licenses?scope=all');
        $all->assertStatus(200);
        $all->assertSee('Feature active template');
        $all->assertSee('Feature inactive template');
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * CSRF token for POSTing through the global csrf filter
     * (tokenRandomize=false in Config\Security; regenerate=true — hash read
     * fresh per request).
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

        $this->loginShieldUser($user);
    }

    private function seedTemplate(string $name, string $slug, bool $isActive): int
    {
        return DatabaseProvider::licenseTemplateRepository()->insert(
            LicenseTemplate::draft($name, $slug, 'Feature fixture', [], $isActive),
        );
    }
}
