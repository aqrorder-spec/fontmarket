<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Identity;

use CodeIgniter\Test\FeatureTestTrait;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Tests\Support\Notification\SpyEmail;
use Tests\Support\TestCase;

/**
 * Email-verification flow over HTTP (AUTH-002 — the PRD §4.1 MVP bullet
 * "verifikasi email"; storefront re-audit 2026-12-26 FM-ST-04): registration
 * dispatches the verification email carrying the one-time link, the emailed
 * link renders the CONFIRMATION page with ZERO state change (an email
 * gateway's prefetch/scanner can never burn the single-use token), and
 * only the deliberate CSRF-protected POST consumes the token and marks the
 * profile verified. Every policy gate (single use, expiry, garbage,
 * superseded tokens) rejects with the SAME generic message (AUTH-001
 * style).
 *
 * Token material is only observable through the email spy — at rest the
 * identity_tokens row carries the SHA-256 hash, never the raw value
 * (asserted here over the real SQL repository + the real Shield user
 * store; the domain-level twin of these gates lives in
 * IdentityTokenPolicyTest).
 *
 * @covers PRD AUTH-001 AUTH-002 AUTH-004
 */
final class EmailVerificationFlowTest extends TestCase
{
    use FeatureTestTrait;

    private SpyEmail $email;

    protected function setUp(): void
    {
        parent::setUp();

        // Kernel emailSender seam → spy (the Identity commands bind it at
        // construction, always fresh — see Identity Config\Services).
        $this->email = new SpyEmail();
        \Config\Services::injectMock('emailSender', $this->email);
    }

    public function testRegistrationDispatchesVerificationEmailAndLinkVerifies(): void
    {
        $user = $this->registerUser('verify-1@example.test', 'verify-1-user');

        $this->assertCount(1, $this->email->sent);
        $this->assertSame('verify-1@example.test', $this->email->sent[0]['to']);
        $this->assertSame('Verify your email address', $this->email->sent[0]['subject']);

        $rawToken = $this->tokenFromEmail(0);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $rawToken);

        // AUTH-002 at-rest policy over the real SQL row: hashed, not raw.
        $this->seeInDatabase('identity_tokens', [
            'user_id'   => $user['id'],
            'purpose'   => IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY,
            'token_hash' => IdentityTokenPolicy::hashOf($rawToken),
            'consumed_at' => null,
        ]);
        $this->dontSeeInDatabase('identity_tokens', ['token_hash' => $rawToken]);
        $this->assertNull($this->profileVerifiedAt($user['id']));

        // FM-ST-04: the emailed link renders the confirmation page —
        // ZERO state change (the token stays unconsumed, the profile
        // stays unverified). The page never reveals validity.
        $page = $this->get('auth/verify?token=' . $rawToken);

        $page->assertOK();
        $page->assertSee('Verify email address');

        $this->assertNull($this->profileVerifiedAt($user['id']));
        $this->seeInDatabase('identity_tokens', [
            'token_hash' => IdentityTokenPolicy::hashOf($rawToken),
            'consumed_at' => null,
        ]);

        // The deliberate POST consumes the token and verifies the address.
        $confirm = $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $rawToken,
        ]);

        $confirm->assertRedirect();

        $this->assertNotNull($this->profileVerifiedAt($user['id']));
        $this->seeInDatabase('audit_logs', ['action' => 'identity.email_verified']);
    }

    public function testTheLinkPrefetchNeverConsumesTheToken(): void
    {
        $user     = $this->registerUser('verify-2@example.test', 'verify-2-user');
        $rawToken = $this->tokenFromEmail(0);

        // Two GETs — the email-scanner/prefetcher pattern. Zero state
        // change no matter how many times the link is fetched.
        $this->get('auth/verify?token=' . $rawToken)->assertOK();
        $this->get('auth/verify?token=' . $rawToken)->assertOK();

        $this->assertNull($this->profileVerifiedAt($user['id']));
        $this->seeInDatabase('identity_tokens', [
            'token_hash' => IdentityTokenPolicy::hashOf($rawToken),
            'consumed_at' => null,
        ]);

        // The deliberate POST still works afterwards.
        $confirm = $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $rawToken,
        ]);

        $confirm->assertRedirect();
        $this->assertNotNull($this->profileVerifiedAt($user['id']));
    }

    public function testConfirmationIsSingleUse(): void
    {
        $user     = $this->registerUser('verify-3@example.test', 'verify-3-user');
        $rawToken = $this->tokenFromEmail(0);

        $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $rawToken,
        ])->assertRedirect();

        $verifiedAt = $this->profileVerifiedAt($user['id']);
        $this->assertNotNull($verifiedAt);

        // Second POST: SAME generic rejection, state untouched (single use).
        $again = $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $rawToken,
        ]);

        $again->assertRedirect();
        $this->assertSame($verifiedAt, $this->profileVerifiedAt($user['id']));
    }

    public function testGarbageAndExpiredTokensAreRejectedGenerically(): void
    {
        $user = $this->registerUser('verify-4@example.test', 'verify-4-user');

        // Garbage token.
        $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => IdentityTokenPolicy::generateRawToken(),
        ])->assertRedirect();

        $this->assertNull($this->profileVerifiedAt($user['id']));

        // Expired token: row staged directly with a past expiry bound.
        // PM-RIDER-03 (S1): the registration's own pending email_verify
        // row is swept first — the pending anchor holds ONE pending row
        // per (user, purpose) (the issue path's own deletePending
        // discipline, now anchored in the schema).
        db()->table('identity_tokens')
            ->where('user_id', $user['id'])
            ->where('purpose', IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY)
            ->where('consumed_at', null)
            ->delete();
        $raw = IdentityTokenPolicy::generateRawToken();
        db()->table('identity_tokens')->insert([
            'user_id'    => $user['id'],
            'purpose'    => IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY,
            'token_hash' => IdentityTokenPolicy::hashOf($raw),
            'expires_at' => '2020-01-01 00:00:00',
            'consumed_at' => null,
        ]);

        $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $raw,
        ])->assertRedirect();

        $this->assertNull($this->profileVerifiedAt($user['id']));
    }

    public function testAuthedResendSupersedesThePendingLink(): void
    {
        $user        = $this->registerUser('verify-5@example.test', 'verify-5-user');
        $staleToken  = $this->tokenFromEmail(0);

        $this->loginShieldUser($this->shieldUser('verify-5@example.test'));

        $resend = $this->withHeaders($this->csrfHeader())->post('account/verify');

        $resend->assertRedirect();
        $this->assertCount(2, $this->email->sent);

        $freshToken = $this->tokenFromEmail(1);
        $this->assertNotSame($staleToken, $freshToken);

        // The re-issued link supersedes: the older link is dead, the new
        // one verifies.
        $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $staleToken,
        ])->assertRedirect();

        $this->assertNull($this->profileVerifiedAt($user['id']));

        $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $freshToken,
        ])->assertRedirect();

        $this->assertNotNull($this->profileVerifiedAt($user['id']));

        // Already verified: the resend is an informational no-op (no new
        // token row, no new email).
        $before = count($this->email->sent);
        $again  = $this->withHeaders($this->csrfHeader())->post('account/verify');

        $again->assertRedirect();
        $this->assertSame($before, count($this->email->sent));
    }

    public function testGuestCannotReachTheResendSurface(): void
    {
        // AUTH-004: session filter gate — the self-service resend never
        // renders for an anonymous request.
        $this->withHeaders($this->csrfHeader())->post('account/verify')->assertRedirect();
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * @return array{id: int} the registered user's row shape
     */
    private function registerUser(string $email, string $username): array
    {
        $this->withHeaders($this->csrfHeader())->post('auth/register', [
            'email'            => $email,
            'username'         => $username,
            'password'         => 'super-secret-passphrase-1',
            'password_confirm' => 'super-secret-passphrase-1',
        ]);

        $row = db()->table('users')->where('username', $username)->get()->getRowArray();

        return ['id' => (int) $row['id']];
    }

    private function shieldUser(string $email): \CodeIgniter\Shield\Entities\User
    {
        $user = service('auth')->getProvider()->findByCredentials(['email' => $email]);

        $this->assertNotNull($user);

        return $user;
    }

    private function tokenFromEmail(int $index): string
    {
        $body = $this->email->sent[$index]['body'];

        $found = preg_match('/token=([0-9a-f]{64})/', $body, $matches);

        $this->assertSame(1, $found, 'verification email must carry the raw token in its link');

        return $matches[1];
    }

    private function profileVerifiedAt(int $userId): ?string
    {
        $row = db()->table('user_profiles')->where('user_id', $userId)->get()->getRowArray();

        return $row === null ? null : $row['email_verified_at'];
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
