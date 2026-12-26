<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Tests\Support\TestCase;

/**
 * S3-M02 (work order §5): the capability endpoint — the JSON surface the
 * browser direct-upload flow consumes (GET /creator/assets/sessions/{id}/
 * capability). The presigned URL is a short-TTL bearer credential: it
 * lives ONLY in this response (never persisted, never logged — the local
 * adapter answers the proxied fallback on this lane).
 *
 * @covers S3-M02
 */
final class UploadCapabilityRouteTest extends TestCase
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

        if (! \Tests\Support\Table::exists('assets')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $this->get('creator/assets/sessions/1/capability')->assertRedirect();
    }

    public function testUnknownSessionIsA404Json(): void
    {
        $this->loginAs('creator');

        $response = $this->get('creator/assets/sessions/9999/capability');

        $response->assertStatus(404);
        $payload = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('not_found', (string) ($payload['error'] ?? ''), 'Foreign/unknown sessions resolve the same 404 (no existence reveal).');
    }

    public function testLocalAdapterAnswersTheProxiedFallbackJson(): void
    {
        $this->loginAs('creator');

        $sessionId = $this->createSession();

        $response = $this->get('creator/assets/sessions/' . $sessionId . '/capability');

        $response->assertStatus(200);
        $payload = json_decode((string) $response->response()->getBody(), true);

        self::assertSame('proxied', (string) ($payload['mode'] ?? ''), 'The local adapter cannot presign — the client falls back to the multipart path.');
        self::assertArrayHasKey('upload', $payload);
        self::assertNull($payload['upload'], 'No presigned URL is issued in the proxied posture.');
        self::assertSame($sessionId, (int) ($payload['session_id'] ?? 0));
        self::assertGreaterThan(0, (int) ($payload['constraints']['max_bytes'] ?? 0), 'The size ceiling constraint is always carried.');
        self::assertSame('SHA256', (string) ($payload['constraints']['checksum_algorithm'] ?? ''));
    }

    public function testAForeignSessionIsTheSame404(): void
    {
        // Creator A creates the session...
        $this->loginAs('creator');
        $sessionId = $this->createSession();

        // ...creator B asks for its capability.
        $this->loginAs('creator');

        $response = $this->get('creator/assets/sessions/' . $sessionId . '/capability');

        $response->assertStatus(404);
    }

    public function testACompletedSessionIsA409(): void
    {
        $this->loginAs('creator');

        $sessionId = $this->createSession();

        db()->table('asset_upload_sessions')->where('id', $sessionId)->update(['status' => 'uploaded']);

        $response = $this->get('creator/assets/sessions/' . $sessionId . '/capability');

        $response->assertStatus(409);
        $payload = json_decode((string) $response->response()->getBody(), true);
        self::assertStringContainsString('no longer active', (string) ($payload['error'] ?? ''));
    }

    public function testABuyerIsDenied403(): void
    {
        $this->loginAs('buyer');

        $response = $this->get('creator/assets/sessions/1/capability');

        $response->assertStatus(403);
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * Create a real session through the HTTP intent route (the same
     * surface the browser uses), then read its id back.
     */
    private function createSession(): int
    {
        $this->post('creator/assets/upload-intents', $this->withCsrf([
            'asset_class' => 'private-master',
            'kind'        => 'font-file',
            'extension'   => 'otf',
        ]));

        $row = db()->table('asset_upload_sessions')->orderBy('id', 'DESC')->limit(1)->get()->getRowArray();

        return (int) ($row['id'] ?? 0);
    }

    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — same posture
     *       as UploadPermissionGateTest.
     */
    private function loginAs(string $group): void
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);
        $user  = new \CodeIgniter\Shield\Entities\User();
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
    }
}
