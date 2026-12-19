<?php

declare(strict_types=1);

namespace Tests\Feature\Common;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Common\Authorization\ActorContextFactory;
use Tests\Support\TestCase;

/**
 * ERN-2 counter gate: the ActorContextFilter must build the request-scoped
 * ActorContext exactly ONCE per request, and the request's consumers must
 * read the SHARED instance (services rebind — no consumer rebuilds it).
 *
 * Instrumentation: ActorContextFactory::buildCount() (process-wide
 * counter, reset per assertion window). Guests, redirects and
 * authenticated full pages are covered; a bound above 1 means the filter
 * or a consumer is rebuilding the context (the P0-2 sharing defect the
 * external audit flagged).
 *
 * @covers AUTH-001 (request-scoped actor context / RBAC-REQ-01)
 */
final class ActorContextSingleBuildTest extends TestCase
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

        $this->ensureUsersStandIn();
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testGuestPublicPageBuildsTheActorContextExactlyOnce(): void
    {
        ActorContextFactory::resetBuildCount();

        $this->get('/')->assertStatus(200);

        self::assertSame(1, ActorContextFactory::buildCount(), 'One build() per public guest request.');
    }

    public function testGuestRedirectToLoginStillBuildsExactlyOnce(): void
    {
        ActorContextFactory::resetBuildCount();

        $this->get('creator/assets')->assertRedirect();

        self::assertSame(1, ActorContextFactory::buildCount(), 'One build() per redirected guest request.');
    }

    public function testAuthenticatedCreatorAreaBuildsExactlyOnceAndSharesTheContext(): void
    {
        $this->loginAs('creator');

        ActorContextFactory::resetBuildCount();

        $response = $this->get('creator/assets');
        $response->assertStatus(200);

        self::assertSame(
            1,
            ActorContextFactory::buildCount(),
            'A full authenticated page (RBAC-gated area) must still build the context exactly once.',
        );

        // Sharing smoke: the filter-bound instance is what consumers read
        // through the service seam, and it reflects THIS request (a guest
        // snapshot would deny the logged-in creator).
        $actor = service('actorContext');

        self::assertInstanceOf(\Common\Authorization\ActorContext::class, $actor);
        self::assertFalse($actor->isGuest(), 'The shared context must carry the logged-in creator.');
    }

    public function testSequentialRequestsEachBuildExactlyOnce(): void
    {
        ActorContextFactory::resetBuildCount();
        $this->get('/')->assertStatus(200);
        self::assertSame(1, ActorContextFactory::buildCount(), 'First request: one build().');

        ActorContextFactory::resetBuildCount();
        $this->get('/')->assertStatus(200);
        self::assertSame(1, ActorContextFactory::buildCount(), 'Second request: one build() again, no accumulation.');
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup. Same posture as UploadPermissionGateTest::loginAs.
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
     * Users stand-in (Shield owns the real table; same guard as the Asset
     * feature lanes).
     */
    private function ensureUsersStandIn(): void
    {
        if (\Tests\Support\Table::exists('users')) {
            return;
        }

        $forge = \Config\Database::forge();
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
