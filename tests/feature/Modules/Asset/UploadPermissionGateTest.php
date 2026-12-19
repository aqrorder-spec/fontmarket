<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Tests\Support\TestCase;

/**
 * Upload permission gate (ASSETS_UPLOAD = assets.upload, creator group;
 * PRD §3.3 permission matrix): session-filtered routes + authoritative
 * use-case checks — guests redirected, buyers denied, creators accepted.
 *
 * Shield API usage follows the documented Shield 1.2 public API —
 * NEEDS_REVIEW at the owner install gate per ADR-0014 (vendor not present
 * in the authoring environment); same helper posture as the License
 * module's feature tests.
 *
 * @covers STR-002 STR-004
 */
final class UploadPermissionGateTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private ?CreateAssetTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureStandIns();

        $this->migration = new CreateAssetTables();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('assets')) {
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

    public function testGuestUploadAreaIsRedirectedToLogin(): void
    {
        $this->get('creator/assets')->assertRedirect();
        $this->get('creator/assets/upload')->assertRedirect();
    }

    public function testGuestCannotInitiateAnUploadIntent(): void
    {
        $this->post('creator/assets/upload-intents', $this->withCsrf([]))->assertRedirect();
    }

    public function testBuyerSeesPermissionDeniedState(): void
    {
        $this->loginAs('buyer');

        $response = $this->get('creator/assets');
        $response->assertStatus(200);
        $response->assertSee('Permission denied');

        $response = $this->get('creator/assets/upload');
        $response->assertStatus(200);
        $response->assertSee('Permission denied');
    }

    public function testBuyerCannotInitiateAnUploadIntent(): void
    {
        $this->loginAs('buyer');

        $this->post('creator/assets/upload-intents', $this->withCsrf([
            'asset_class' => 'private-master',
            'kind'        => 'font-file',
            'extension'   => 'otf',
        ]))
            ->assertStatus(403);
    }

    public function testCreatorSeesTheUploadAreaWithNoAssetsState(): void
    {
        $this->loginAs('creator');

        $response = $this->get('creator/assets');
        $response->assertStatus(200);
        $response->assertSee('Your assets');
        $response->assertSee('No assets yet');
    }

    public function testCreatorCanInitiateAnUploadIntent(): void
    {
        $this->loginAs('creator');

        $this->post('creator/assets/upload-intents', $this->withCsrf([
            'asset_class'  => 'private-master',
            'kind'         => 'font-file',
            'extension'    => 'otf',
            'original_filename' => 'master.otf',
        ]))->assertRedirect();

        $row = db()->table('asset_upload_sessions')
            ->where('status', 'initiated')
            ->limit(1)
            ->get()
            ->getRowArray();

        $this->assertNotNull($row, 'The intent must persist an initiated session.');
        $this->assertSame('private-master', $row['asset_class']);
        $this->assertSame('master.otf', $row['original_filename']);
        // STR-002: the staging key is server-minted — the client filename
        // never appears inside it.
        $this->assertStringStartsWith('quarantine-staging/', (string) $row['staging_key']);
        $this->assertStringNotContainsString('master.otf', (string) $row['staging_key']);
    }

    public function testCreatorCannotInitiateWithAnUnknownClassOrFormat(): void
    {
        $this->loginAs('creator');

        $this->post('creator/assets/upload-intents', $this->withCsrf([
            'asset_class' => 'quarantine-staging', // system-internal class
            'kind'        => 'font-file',
            'extension'   => 'otf',
        ]))->assertRedirect();

        // Validation failed BEFORE any use-case call: no session row exists.
        $this->assertSame(
            0,
            db()->table('asset_upload_sessions')->countAllResults(),
            'Invalid class input must not create an upload session.',
        );
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * CSRF token for POSTing through the global csrf filter
     * (tokenRandomize=false in Config\Security; regenerate=true).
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

    /**
     * users/products stand-ins (Shield + Catalog own the real tables).
     */
    private function ensureStandIns(): void
    {
        $forge = \Config\Database::forge();

        if (! \Tests\Support\Table::exists('users')) {
            $forge->addField([
                'id' => [
                    'type'           => 'BIGINT',
                    'constraint'     => 20,
                    'unsigned'       => true,
                    'auto_increment' => true,
                ],
                'email' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 255,
                ],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('users', true);
        }

        if (! \Tests\Support\Table::exists('products')) {
            $forge->addField([
                'id' => [
                    'type'           => 'BIGINT',
                    'constraint'     => 20,
                    'unsigned'       => true,
                    'auto_increment' => true,
                ],
                'slug' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 191,
                ],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('products', true);
        }
    }
}
