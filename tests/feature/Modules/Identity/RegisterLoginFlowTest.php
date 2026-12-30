<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Identity;

use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Modules\Identity\Database\Migrations\CreateUserProfiles;
use Tests\Support\TestCase;

/**
 * Auth surface behavior over HTTP (CI4 feature client, SQLite tests group):
 * no-enumeration login responses, guest blocked from /account (server-side
 * gate), registration side effects (buyer group + profile row).
 *
 * Shield tables come from Shield's own migrations (run by the owner
 * environment `php spark migrate --all`; requires the composer install —
 * ADR-0014). The Identity migration is applied explicitly per test because
 * module namespaces are not scanned by the default migration runner
 * (single `Modules` PSR-4 root — see app/Config/Autoload.php).
 *
 * @covers PRD AUTH-001 AUTH-003 AUTH-004
 */
final class RegisterLoginFlowTest extends TestCase
{
    use FeatureTestTrait;

    /**
     * Valid registration payload shared by the flow tests.
     *
     * @var array<string, string>
     */
    private const NEW_USER = [
        'email'            => 'someone@example.test',
        'username'         => 'someone',
        'password'         => 'super-secret-passphrase-1',
        'password_confirm' => 'super-secret-passphrase-1',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Identity migration (module namespace — applied explicitly,
        // guarded: the once-migration may already have created it).
        if (! \Tests\Support\Table::exists('user_profiles')) {
            (new CreateUserProfiles())->up();
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::clear('user_profiles');

        parent::tearDown();
    }

    public function testLoginPageRendersForm(): void
    {
        $response = $this->get('auth/login');

        $response->assertOK();
        $response->assertSee('Sign in', 'h1');
        // CI4's DOMParser attribute selectors accept UNQUOTED values only
        // (parseSelector -> XPath attr); quoted values produce invalid XPath.
        $response->assertSeeElement('input[name=password]');
        $response->assertSeeElement('input[name=email]');
    }

    public function testLoginFailureIsGenericForUnknownEmailAndWrongPassword(): void
    {
        $this->registerUser(self::NEW_USER);

        // AUTH-001: unknown email and wrong password must produce the SAME
        // generic flash on the re-rendered login form — no account-existence
        // signal anywhere in the page (email repopulation of the visitor's
        // own input via old() is fine; wording is not).
        $unknown = $this->failedLoginPage('ghost@example.test', 'totally-wrong-pass');
        $wrong   = $this->failedLoginPage(self::NEW_USER['email'], 'not-the-right-one');

        $unknown->assertSee('Invalid email or password.');
        $wrong->assertSee('Invalid email or password.');

        $unknown->assertDontSee('is not registered');
        $unknown->assertDontSee('user not found');
        $wrong->assertDontSee('is not registered');
        $wrong->assertDontSee('user not found');
    }

    public function testGuestIsRedirectedAwayFromAccountArea(): void
    {
        // AUTH-004: server-side session gate (Shield `session` filter) —
        // the account page must never render for an anonymous request.
        $response = $this->get('account');

        $response->assertRedirect();
        $response->assertDontSee('Your account', 'h1');
    }

    public function testRegistrationAddsBuyerGroupAndProfileRow(): void
    {
        // A DISTINCT payload: testLoginFailureIsGeneric... registers
        // self::NEW_USER earlier in this class, and Shield users rows are
        // never truncated between tests (a second registration under the
        // same username/email would fail on the UNIQUE identities).
        $payload = array_merge(self::NEW_USER, [
            'email'    => 'buyer-row@example.test',
            'username' => 'buyer-row-user',
        ]);

        $response = $this->registerUser($payload);

        $response->assertRedirect();

        // permission-matrix "Role assignment": registration → buyer group.
        // @todo NEEDS_REVIEW (ADR-0014): Shield join-table name verified at
        // install; assertion granularity intentionally coarse.
        $this->seeInDatabase('auth_groups_users', ['group' => 'buyer']);
        $this->seeInDatabase('user_profiles', ['display_name' => null]);
    }

    public function testRegistrationRejectsMismatchedPasswordConfirmation(): void
    {
        $payload = array_merge(self::NEW_USER, ['password_confirm' => 'another-value-entirely']);

        $response = $this->registerUser($payload);

        // Bounced back to the form; no account state was created.
        $response->assertRedirect();
        $this->dontSeeInDatabase('user_profiles', ['display_name' => null]);
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 PM5-IDN-04, 2026-12-30): a 31-character
     * username is refused by VALIDATION (the Shield users.username
     * varchar(30) floor) and never reaches the registration transaction
     * (on MySQL strict mode it used to die there with the generic
     * "Registration could not be completed" flash); the 30-character
     * bound itself still registers cleanly.
     */
    public function testRegistrationRejectsAUsernameLongerThanTheShieldColumn(): void
    {
        $payload = array_merge(self::NEW_USER, [
            'email'    => 'username-bound@example.test',
            'username' => str_repeat('a', 31),
        ]);

        $response = $this->registerUser($payload);

        $response->assertRedirect();
        $this->dontSeeInDatabase('users', ['username' => str_repeat('a', 31)]);
        $this->dontSeeInDatabase('user_profiles', ['user_id' => 0]);
    }

    public function testRegistrationAcceptsAUsernameAtTheShieldColumnBound(): void
    {
        $payload = array_merge(self::NEW_USER, [
            'email'    => 'username-bound-ok@example.test',
            'username' => str_repeat('b', 30),
        ]);

        $response = $this->registerUser($payload);

        $response->assertRedirect();
        $this->seeInDatabase('users', ['username' => str_repeat('b', 30)]);
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * @param array<string, string> $payload
     */
    private function registerUser(array $payload): TestResponse
    {
        return $this->withHeaders($this->csrfHeader())->post('auth/register', $payload);
    }

    /**
     * POSTs a failing login, then GETs the login form the redirect lands on
     * (flashdata renders on the follow-up request, not on the redirect).
     */
    private function failedLoginPage(string $email, string $password): TestResponse
    {
        $this->withHeaders($this->csrfHeader())->post('auth/login', [
            'email'    => $email,
            'password' => $password,
        ]);

        // CI4's FeatureTestTrait blanks $_SESSION for every request and
        // restores only the pre-test snapshot afterwards — the flash +
        // old-input the POST's redirect wrote never reach the follow-up GET.
        // Capture the POST's flash payload and re-seed the GET with it so
        // the re-rendered form is exactly what a real browser would see.
        $flashVars = $_SESSION['__ci_vars'] ?? [];
        $seed      = ['__ci_vars' => $flashVars];

        foreach (array_keys($flashVars) as $flashKey) {
            $seed[$flashKey] = $_SESSION[$flashKey] ?? null;
        }

        return $this->withSession($seed)->get('auth/login');
    }

    /**
     * CSRF token header (global CSRF filter guards POSTs — PRD §14.1 L4).
     *
     * @return array<string, string>
     */
    private function csrfHeader(): array
    {
        return ['X-CSRF-TOKEN' => csrf_hash()];
    }

    /**
     * Raw DB assertions on the shared tests connection (seeInDatabase
     * equivalent without pulling in the DatabaseTestTrait migration flow).
     */
    private function seeInDatabase(string $table, array $where): void
    {
        $count = \Config\Database::connect()->table($table)->where($where)->countAllResults();

        $this->assertSame(1, $count, sprintf('Expected one matching row in %s: %s', $table, json_encode($where)));
    }

    private function dontSeeInDatabase(string $table, array $where): void
    {
        $count = \Config\Database::connect()->table($table)->where($where)->countAllResults();

        $this->assertSame(0, $count, sprintf('Expected no matching row in %s: %s', $table, json_encode($where)));
    }
}
