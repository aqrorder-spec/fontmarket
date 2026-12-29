<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Admin;

use CodeIgniter\Test\FeatureTestTrait;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Tests\Support\TestCase;

/**
 * Admin surface access control (PRD §6.14 ADM; CHK-003 discipline):
 *  - all three admin surfaces sit behind the session filter (guests are
 *    pushed to the login entry);
 *  - /admin/audit requires ADMIN_AUDIT_READ — a buyer is denied by the
 *    Authorizer gate the controller consults;
 *  - /admin/users requires ADMIN_USERS_MANAGE — same negative;
 *  - the umbrella /admin dashboard gates per-tile (an actor holding one
 *    of the dashboard read permissions sees exactly their tiles).
 *
 * @covers ADM (admin surface gating)
 */
final class AdminAccessTest extends TestCase
{
    use FeatureTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    // ----------------------------------------------------------------
    // Session gates (AUTH-004: every admin surface behind the session
    // filter — guest redirect negatives)
    // ----------------------------------------------------------------

    public function testGuestIsRedirectedToLoginFromAdminDashboard(): void
    {
        $result = $this->get('admin');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString(
            'login',
            (string) $result->getRedirectUrl(),
            'The session filter pushes unauthenticated visitors to the login entry.',
        );
    }

    public function testGuestIsRedirectedToLoginFromAdminAuditViewer(): void
    {
        $result = $this->get('admin/audit');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    public function testGuestIsRedirectedToLoginFromAdminUsersMonitor(): void
    {
        $result = $this->get('admin/users');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    // ----------------------------------------------------------------
    // Permission gates (buyer negatives — the controllers consult the
    // Authorizer, never trust the route alone)
    // ----------------------------------------------------------------

    public function testBuyerIsDeniedTheAuditReadPermission(): void
    {
        $buyer = $this->actorContext(21, ['buyer'], []);

        self::assertFalse(
            Authorizer::forActor($buyer)->can(Permissions::ADMIN_AUDIT_READ),
            'A buyer never carries admin.audit.read.',
        );

        $this->expectException(AuthorizationDeniedException::class);

        Authorizer::forActor($buyer)->requirePermission(Permissions::ADMIN_AUDIT_READ);
    }

    public function testBuyerIsDeniedTheUsersManagePermission(): void
    {
        $buyer = $this->actorContext(21, ['buyer'], []);

        self::assertFalse(
            Authorizer::forActor($buyer)->can(Permissions::ADMIN_USERS_MANAGE),
            'A buyer never carries admin.users.manage.',
        );

        $this->expectException(AuthorizationDeniedException::class);

        Authorizer::forActor($buyer)->requirePermission(Permissions::ADMIN_USERS_MANAGE);
    }

    public function testAdminActorCarriesBothAdminReadGates(): void
    {
        $admin = $this->actorContext(1, ['admin'], [
            Permissions::ADMIN_AUDIT_READ,
            Permissions::ADMIN_USERS_MANAGE,
        ]);

        $authorizer = Authorizer::forActor($admin);

        self::assertTrue($authorizer->can(Permissions::ADMIN_AUDIT_READ));
        self::assertTrue($authorizer->can(Permissions::ADMIN_USERS_MANAGE));
    }

    public function testModeratorActorCanReadAuditButNotManageUsers(): void
    {
        $moderator = $this->actorContext(2, ['admin'], [
            Permissions::ADMIN_AUDIT_READ,
        ]);

        $authorizer = Authorizer::forActor($moderator);

        self::assertTrue($authorizer->can(Permissions::ADMIN_AUDIT_READ), 'Audit viewer access.');
        self::assertFalse($authorizer->can(Permissions::ADMIN_USERS_MANAGE), 'Users monitor still denied.');
    }

    // ----------------------------------------------------------------
    // PM5-REM-02 (PM-AUD-05 PM5-ADM-03): a logged-in buyer on the three
    // admin routes is denied with 403 SEMANTICS. The feature harness
    // rethrows what production renders, so the caught denial must carry
    // the HTTPExceptionInterface + code 403; if the harness ever renders
    // instead, the lane accepts a 403 response — never a 500, never
    // anything else.
    // ----------------------------------------------------------------

    /**
     * @dataProvider provideAdminRoutes
     */
    public function testABuyerOnTheAdminRoutesIsDeniedWith403Semantics(string $route): void
    {
        $this->loginBuyer();

        try {
            $result = $this->get($route);

            $status = $result->response()->getStatusCode();

            self::assertSame(
                403,
                $status,
                sprintf('PM5-ADM-03: the rendered denial is a 403 (observed %d on %s).', $status, $route),
            );
        } catch (AuthorizationDeniedException $denied) {
            // The harness rethrows what production renders.
            self::assertInstanceOf(
                \CodeIgniter\Exceptions\HTTPExceptionInterface::class,
                $denied,
                'PM5-ADM-03: the uncaught denial carries HTTP semantics by construction.',
            );
            self::assertSame(403, $denied->getCode(), 'PM5-ADM-03: the uncaught denial renders 403 — never a 500.');
        }
    }

    /**
     * @return list<list<string>>
     */
    public static function provideAdminRoutes(): array
    {
        return [
            ['admin'],
            ['admin/audit'],
            ['admin/users'],
        ];
    }

    private function loginBuyer(): void
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'admin_route_buyer_' . $suffix,
            'email'    => 'admin_route_buyer_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup('buyer');

        $this->loginShieldUser($user);
    }
}
