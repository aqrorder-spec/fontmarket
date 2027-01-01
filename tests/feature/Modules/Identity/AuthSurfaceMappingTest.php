<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Identity;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\TestCase;
use Tests\Support\Table;

/**
 * PM-RIDER-03 (PM-AUD-05 §2.4, 2027-01-01): the Identity HTTP lanes the
 * audit counted missing — GET /auth/register|forgot|reset, the /login
 * back-compat alias, POST /logout, POST /account. The POST rate-limit
 * lanes (register/forgot/reset — login had one) ride beside them in
 * RateLimitFilterTest.
 *
 * @covers PM5 §2.4 Identity lanes
 */
final class AuthSurfaceMappingTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testTheRegisterFormRendersForAGuest(): void
    {
        $result = $this->get('auth/register');

        $result->assertStatus(200);
        $result->assertSee('Create your account');
    }

    public function testTheForgotFormRendersForAGuest(): void
    {
        $result = $this->get('auth/forgot');

        $result->assertStatus(200);
        $result->assertSee('Reset your password');
    }

    public function testTheResetFormRendersForAGuest(): void
    {
        $result = $this->get('auth/reset?token=abc&email=guest@example.test');

        $result->assertStatus(200);
        $result->assertSee('Choose a new password');
    }

    public function testTheLoginAliasRedirectsToTheCanonicalRoute(): void
    {
        $result = $this->get('login');

        $result->assertRedirect();

        self::assertStringContainsString(
            '/auth/login',
            $result->response()->getHeader('Location')->getValue(),
            'The /login layout alias 302s to the canonical auth route.',
        );
    }

    public function testAGuestPostLogoutRedirectsToLogin(): void
    {
        $result = $this->post('logout', $this->withCsrf([]));

        $result->assertRedirect();

        // The session filter's own target is /login (itself the alias that
        // 302s to /auth/login — the alias lane above pins that hop).
        self::assertStringContainsString(
            '/login',
            $result->response()->getHeader('Location')->getValue(),
            'The session-filtered logout answers a guest with the login redirect, never an error.',
        );
    }

    public function testAGuestPostAccountRedirectsToLogin(): void
    {
        $result = $this->post('account', $this->withCsrf(['display_name' => 'Nope']));

        $result->assertRedirect();

        self::assertStringContainsString(
            '/login',
            $result->response()->getHeader('Location')->getValue(),
            'The session-filtered account POST answers a guest with the login redirect.',
        );
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }
}
