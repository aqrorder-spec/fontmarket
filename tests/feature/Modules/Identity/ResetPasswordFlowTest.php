<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Identity;

use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Tests\Support\Notification\SpyEmail;
use Tests\Support\TestCase;

/**
 * Password-reset flow over HTTP (AUTH-002 — the PRD §4.1 MVP bullet
 * "reset password"): the forgotten-password request delivers the one-time
 * link by email for REGISTERED addresses only (unknown addresses get the
 * IDENTICAL generic response — AUTH-001 no-enumeration), the link's form
 * consumption changes the password through the real Shield identity
 * store, and every policy gate (single use, expiry, garbage) rejects
 * with the SAME generic message.
 *
 * At rest the identity_tokens row carries the SHA-256 hash, never the raw
 * value; the login-with-new-password assertion proves the Shield
 * email-identity hash was really re-written. FM-ST-10 (storefront
 * re-audit 2026-12-26): the transport's accepted-vs-rejected OUTCOME is
 * audited with the request event (delivered true/false) while the client
 * flash stays generic — no account enumeration either way.
 *
 * Shield-state note: the Session guard memoizes LOGGED-IN state inside
 * the process-shared Authentication cache (see Tests\Support\TestCase),
 * so every login attempt / guest-surface POST below is preceded by
 * resetAuthState() — the /auth/* routes sit behind the `noauth` filter,
 * which bounces signed-in users away BEFORE the controller runs.
 *
 * @covers PRD AUTH-001 AUTH-002
 */
final class ResetPasswordFlowTest extends TestCase
{
    use FeatureTestTrait;

    private const PASSWORD = 'super-secret-passphrase-1';

    private SpyEmail $email;

    protected function setUp(): void
    {
        parent::setUp();

        // Kernel emailSender seam → spy (the Identity commands bind it at
        // construction, always fresh — see Identity Config\Services).
        $this->email = new SpyEmail();
        \Config\Services::injectMock('emailSender', $this->email);
    }

    public function testResetLinkChangesThePasswordEndToEnd(): void
    {
        $user = $this->registerUser('reset-1@example.test', 'reset-1-user');

        $forgot = $this->withHeaders($this->csrfHeader())->post('auth/forgot', [
            'email' => 'reset-1@example.test',
        ]);

        $forgot->assertRedirect();
        $this->redirectsTo($forgot, 'auth/forgot');

        // Registration sent the AUTH-002 verification email first; the
        // reset link is the SECOND message on the spy.
        $this->assertCount(2, $this->email->sent);
        $this->assertSame('Verify your email address', $this->email->sent[0]['subject']);
        $this->assertSame('reset-1@example.test', $this->email->sent[1]['to']);
        $this->assertSame('Reset your password', $this->email->sent[1]['subject']);

        $rawToken = $this->tokenFromEmail(1);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $rawToken);

        // At-rest policy over the real SQL row: hashed, not raw; the link
        // carries the email the form needs (pre-filled by the link).
        $this->seeInDatabase('identity_tokens', [
            'user_id'    => $user['id'],
            'purpose'    => IdentityTokenPolicy::PURPOSE_PASSWORD_RESET,
            'token_hash' => IdentityTokenPolicy::hashOf($rawToken),
            'consumed_at' => null,
        ]);
        $this->dontSeeInDatabase('identity_tokens', ['token_hash' => $rawToken]);
        $this->assertStringContainsString(
            'email=reset-1%40example.test',
            $this->email->sent[1]['body'],
        );

        // FM-ST-10: the transport OUTCOME is audited with the request
        // event — delivered here (the spy accepted the message).
        $requested = db()->table('audit_logs')
            ->where('action', 'identity.password_reset_requested')
            ->get()->getRowArray();

        $this->assertNotNull($requested);
        $this->assertSame(['delivered' => true], json_decode((string) $requested['context'], true));

        // The new password is accepted by the form rules and the command.
        $reset = $this->resetWith('reset-1@example.test', $rawToken, 'totally-new-passphrase-9');

        $reset->assertRedirect();
        $this->redirectsTo($reset, 'auth/login');

        // The Shield identity hash was really re-written: the OLD
        // password no longer authenticates, the NEW one does.
        $this->loginFails('reset-1@example.test', self::PASSWORD);
        $this->loginSucceeds('reset-1@example.test', 'totally-new-passphrase-9');

        // Single use: the row is consumed (timestamp recorded at rest).
        $row = db()->table('identity_tokens')
            ->where('token_hash', IdentityTokenPolicy::hashOf($rawToken))
            ->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertNotNull($row['consumed_at']);

        $this->seeInDatabase('audit_logs', ['action' => 'identity.password_reset_completed']);
    }

    public function testResetTokenIsSingleUse(): void
    {
        $this->registerUser('reset-2@example.test', 'reset-2-user');
        $this->requestReset('reset-2@example.test');
        $rawToken = $this->tokenFromEmail(1);

        $this->resetWith('reset-2@example.test', $rawToken, 'first-new-passphrase-7')->assertRedirect();
        $this->loginSucceeds('reset-2@example.test', 'first-new-passphrase-7');

        // The SAME token cannot change the password again (single use).
        $second = $this->resetWith('reset-2@example.test', $rawToken, 'second-new-passphrase-8');

        $second->assertRedirect();
        $this->loginFails('reset-2@example.test', 'second-new-passphrase-8');
        $this->loginSucceeds('reset-2@example.test', 'first-new-passphrase-7');
    }

    public function testUnknownEmailAnswersIdenticallyAndSendsNothing(): void
    {
        $this->registerUser('reset-3@example.test', 'reset-3-user');

        $known = $this->withHeaders($this->csrfHeader())->post('auth/forgot', [
            'email' => 'reset-3@example.test',
        ]);
        $unknown = $this->withHeaders($this->csrfHeader())->post('auth/forgot', [
            'email' => 'ghost@example.test',
        ]);

        // AUTH-001: identical redirect target for registered and unknown
        // addresses — no enumeration signal.
        $this->redirectsTo($known, 'auth/forgot');
        $this->redirectsTo($unknown, 'auth/forgot');

        // Two emails total (registration verification + the registered
        // address's reset link); NONE for the ghost — and exactly TWO token
        // rows exist in the whole table (the verification + the reset),
        // both owned by the registered user: the ghost got NO row ever.
        $this->assertCount(2, $this->email->sent);
        $rows = db()->table('identity_tokens')->countAllResults();
        $this->assertSame(2, $rows);
        $resetRows = db()->table('identity_tokens')
            ->where('purpose', IdentityTokenPolicy::PURPOSE_PASSWORD_RESET)
            ->countAllResults();
        $this->assertSame(1, $resetRows);
    }

    public function testTransportRejectionIsAuditedWithoutEnumeration(): void
    {
        $this->registerUser('reset-5@example.test', 'reset-5-user');

        // The transport REJECTS the reset email (false return, no throw —
        // the exact invisible-to-logs path FM-ST-10 closes).
        $rejecting = new SpyEmail(false);
        \Config\Services::injectMock('emailSender', $rejecting);

        $this->resetAuthState();
        $forgot = $this->withHeaders($this->csrfHeader())->post('auth/forgot', [
            'email' => 'reset-5@example.test',
        ]);

        $forgot->assertRedirect();
        $this->redirectsTo($forgot, 'auth/forgot');

        // The token row is still issued, no message is recorded on the
        // rejecting transport, and the requested event is audited with the
        // REJECTED delivery outcome — observable without any
        // account-enumeration signal to the client (the flash is generic).
        $this->assertSame(1, db()->table('identity_tokens')
            ->where('purpose', IdentityTokenPolicy::PURPOSE_PASSWORD_RESET)
            ->countAllResults());
        $this->assertSame(0, count($rejecting->sent));

        $requested = db()->table('audit_logs')
            ->where('action', 'identity.password_reset_requested')
            ->get()->getRowArray();

        $this->assertNotNull($requested);
        $this->assertSame(['delivered' => false], json_decode((string) $requested['context'], true));
    }

    public function testGarbageAndExpiredTokensAreRejectedGenerically(): void
    {
        $user = $this->registerUser('reset-4@example.test', 'reset-4-user');

        // Garbage token.
        $this->resetWith('reset-4@example.test', IdentityTokenPolicy::generateRawToken(), 'attack-passphrase-1')->assertRedirect();
        $this->loginSucceeds('reset-4@example.test', self::PASSWORD);

        // Expired token: staged directly with a past expiry bound.
        $raw = IdentityTokenPolicy::generateRawToken();
        db()->table('identity_tokens')->insert([
            'user_id'    => $user['id'],
            'purpose'    => IdentityTokenPolicy::PURPOSE_PASSWORD_RESET,
            'token_hash' => IdentityTokenPolicy::hashOf($raw),
            'expires_at' => '2020-01-01 00:00:00',
            'consumed_at' => null,
        ]);

        $this->resetWith('reset-4@example.test', $raw, 'expired-passphrase-2')->assertRedirect();
        $this->loginSucceeds('reset-4@example.test', self::PASSWORD);
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * Clears the memoized Shield logged-in state + session payload so the
     * next feature request behaves as anonymous (mirror of the internals
     * of Tests\Support\TestCase::loginShieldUser).
     */
    private function resetAuthState(): void
    {
        helper('auth');

        $field = setting('Auth.sessionConfig')['field'] ?? 'user';
        session()->remove($field);

        try {
            session()->destroy();
        } catch (\Throwable $sessionUnavailable) {
            // Lanes without a booted session skip.
        }

        $auth = service('auth');

        if ($auth instanceof \CodeIgniter\Shield\Auth) {
            $prop = new \ReflectionProperty($auth, 'authenticate');
            $authentication = $prop->getValue($auth);

            if ($authentication !== null) {
                (new \ReflectionProperty($authentication, 'instances'))->setValue($authentication, []);
            }
        }
    }

    private function redirectsTo(TestResponse $response, string $path): void
    {
        $url = $response->getRedirectUrl();

        $this->assertNotNull($url, 'expected a redirect Location header');
        $this->assertStringContainsString($path, (string) $url);
    }

    /**
     * @return array{id: int}
     */
    private function registerUser(string $email, string $username): array
    {
        $this->withHeaders($this->csrfHeader())->post('auth/register', [
            'email'            => $email,
            'username'         => $username,
            'password'         => self::PASSWORD,
            'password_confirm' => self::PASSWORD,
        ]);

        $row = db()->table('users')->where('username', $username)->get()->getRowArray();

        $this->assertNotNull($row, 'registration must create the Shield users row');

        return ['id' => (int) $row['id']];
    }

    private function requestReset(string $email): void
    {
        $this->resetAuthState();

        $this->withHeaders($this->csrfHeader())->post('auth/forgot', ['email' => $email]);
    }

    private function resetWith(string $email, string $token, string $newPassword): TestResponse
    {
        $this->resetAuthState();

        return $this->withHeaders($this->csrfHeader())->post('auth/reset', [
            'token'            => $token,
            'email'            => $email,
            'password'         => $newPassword,
            'password_confirm' => $newPassword,
        ]);
    }

    private function tokenFromEmail(int $index = 0): string
    {
        $body  = $this->email->sent[$index]['body'];
        $found = preg_match('/token=([0-9a-f]{64})/', $body, $matches);

        $this->assertSame(1, $found, 'reset email must carry the raw token in its link');

        return $matches[1];
    }

    private function loginSucceeds(string $email, string $password): void
    {
        $this->resetAuthState();

        $response = $this->withHeaders($this->csrfHeader())->post('auth/login', [
            'email'    => $email,
            'password' => $password,
        ]);

        $response->assertRedirect();
        $this->redirectsTo($response, 'account');
    }

    private function loginFails(string $email, string $password): void
    {
        $this->resetAuthState();

        $response = $this->withHeaders($this->csrfHeader())->post('auth/login', [
            'email'    => $email,
            'password' => $password,
        ]);

        $response->assertRedirect();
        $this->redirectsTo($response, 'auth/login');
    }

    /**
     * @return array<string, string>
     */
    private function csrfHeader(): array
    {
        return ['X-CSRF-TOKEN' => csrf_hash()];
    }

    private function seeInDatabase(string $table, array $where): void
    {
        $count = db()->table($table)->where($where)->countAllResults();

        $this->assertSame(1, $count, sprintf('Expected one matching row in %s: %s', $table, json_encode($where)));
    }

    private function dontSeeInDatabase(string $table, array $where): void
    {
        $count = db()->table($table)->where($where)->countAllResults();

        $this->assertSame(0, $count, sprintf('Expected no matching row in %s: %s', $table, json_encode($where)));
    }
}
