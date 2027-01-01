<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Identity;

use CodeIgniter\Test\FeatureTestTrait;
use Modules\Identity\Application\Commands\VerifyEmail;
use Modules\Identity\Config\Services as IdentityServices;
use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\Entities\UserProfile;
use Modules\Identity\Domain\IdentityTokenPolicy;
use RuntimeException;
use Tests\Support\Notification\SpyEmail;
use Tests\Support\TestCase;
use Throwable;

/**
 * FM-ST-15 (STOREFRONT Batch F, work order 2026-12-26): the email-
 * verification mutation sequence — the conditional token claim, the
 * pending-sibling sweep, the profile stamp and the success audit — must
 * behave as ONE atomic unit over the PERSISTED state (the SQLite feature
 * lane; the real-MySQL race evidence lives in tests/mysql-concurrency/
 * VerifyEmailConcurrencyTest.php — SQLite is regression only, never
 * MySQL concurrency evidence).
 *
 * Lane map (the work order's F15-T01..T05):
 *   T01 — a profile-persistence failure rolls the WHOLE unit back
 *         (zero consumed token, zero sweep, zero stamp, zero audit);
 *   T02 — a missing profile row is a ROLLBACK failure, never a silent
 *         success with the token consumed;
 *   T03 — a successful verification commits ALL state atomically (one
 *         consumption, swept siblings, one stamp, exactly one audit);
 *   T04 — GET stays side-effect-free (the FM-ST-04 prefetch contract);
 *   T05 — every invalid-token class answers with the ONE generic
 *         redirect and zero state change.
 *
 * @covers FM-ST-15
 */
final class EmailVerificationAtomicityTest extends TestCase
{
    use FeatureTestTrait;

    private SpyEmail $email;

    protected function setUp(): void
    {
        parent::setUp();

        // Kernel emailSender seam -> spy (the Identity commands bind it
        // at construction, always fresh — see Identity Config\Services).
        $this->email = new SpyEmail();
        \Config\Services::injectMock('emailSender', $this->email);
    }

    public function testProfilePersistenceFailureRollsBackTheTokenClaim(): void
    {
        // F15-T01: the token is claimed, then the profile update fails —
        // the WHOLE unit must roll back over the persisted state.
        $user     = $this->registerUser('f15-t01@example.test', 'f15-t01-user');
        $rawToken = $this->tokenFromEmail(0);
        // PM-RIDER-03 (S1): the pending anchor holds ONE pending row per
        // (user, purpose) — the surviving sibling is the cross-purpose one
        // (the second email_verify sibling the lane used to stage was the
        // anchor's own defect class, a second pending link for one user).
        $sibling  = $this->stagePendingToken($user['id'], '+1 day', IdentityTokenPolicy::PURPOSE_PASSWORD_RESET);

        $command = $this->buildCommand($this->failingProfileRepository());

        $verified = false;
        $escaped  = null;

        try {
            $verified = $command->handle($rawToken);
        } catch (Throwable $escaped) {
        }

        $this->assertNull($escaped, 'F15-T01: the persistence failure must be absorbed safely, never escape the command');
        $this->assertFalse($verified, 'F15-T01: the operation must report the generic failure');

        // The claim rolled back: the token row stays unconsumed.
        $this->seeInDatabase('identity_tokens', [
            'token_hash'  => IdentityTokenPolicy::hashOf($rawToken),
            'consumed_at' => null,
        ]);

        // The sweep rolled back: the sibling pending row survives.
        $this->seeInDatabase('identity_tokens', [
            'token_hash'  => IdentityTokenPolicy::hashOf($sibling),
            'consumed_at' => null,
        ]);

        // The stamp never landed.
        $this->assertNull($this->profileVerifiedAt($user['id']));

        // The success audit never landed.
        $this->assertSame(0, db()->table('audit_logs')
            ->where('action', 'identity.email_verified')
            ->countAllResults());
    }

    public function testMissingProfileRollsBackTheClaim(): void
    {
        // F15-T02: a user row without its profile is LEGAL database
        // state (the FK runs profile -> user only) — verification must
        // treat it as a consistency FAILURE and roll the claim back,
        // never silently consume the token and answer success.
        $user     = $this->registerUser('f15-t02@example.test', 'f15-t02-user');
        $rawToken = $this->tokenFromEmail(0);
        // PM-RIDER-03 (S1): the pending anchor holds ONE pending row per
        // (user, purpose) — the surviving sibling is the cross-purpose one
        // (the second email_verify sibling the lane used to stage was the
        // anchor's own defect class, a second pending link for one user).
        $sibling  = $this->stagePendingToken($user['id'], '+1 day', IdentityTokenPolicy::PURPOSE_PASSWORD_RESET);

        db()->table('user_profiles')->where('user_id', $user['id'])->delete();

        $confirm = $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $rawToken,
        ]);

        $confirm->assertRedirect();

        $this->seeInDatabase('identity_tokens', [
            'token_hash'  => IdentityTokenPolicy::hashOf($rawToken),
            'consumed_at' => null,
        ]);
        $this->seeInDatabase('identity_tokens', [
            'token_hash'  => IdentityTokenPolicy::hashOf($sibling),
            'consumed_at' => null,
        ]);
        $this->assertSame(0, db()->table('audit_logs')
            ->where('action', 'identity.email_verified')
            ->countAllResults());
    }

    public function testSuccessfulVerificationCommitsAllState(): void
    {
        // F15-T03: the happy path commits every mutation as one unit.
        $user     = $this->registerUser('f15-t03@example.test', 'f15-t03-user');
        $rawToken = $this->tokenFromEmail(0);
        // PM-RIDER-03 (S1): the pending anchor holds ONE pending row per
        // (user, purpose) — the surviving sibling is the cross-purpose one
        // (the second email_verify sibling the lane used to stage was the
        // anchor's own defect class, a second pending link for one user).
        $sibling  = $this->stagePendingToken($user['id'], '+1 day', IdentityTokenPolicy::PURPOSE_PASSWORD_RESET);

        $confirm = $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $rawToken,
        ]);

        $confirm->assertRedirect();

        $row = db()->table('identity_tokens')
            ->where('token_hash', IdentityTokenPolicy::hashOf($rawToken))
            ->get()->getRowArray();

        $this->assertNotNull($row);
        $this->assertNotNull($row['consumed_at'], 'the one-time token is consumed');

        // PM-RIDER-03 (S1): the surviving sibling is the cross-purpose one
        // — the claim sweeps same-purpose pendings only, and the anchor
        // already forbids a second pending email_verify row.
        $this->seeInDatabase('identity_tokens', [
            'token_hash'  => IdentityTokenPolicy::hashOf($sibling),
            'consumed_at' => null,
        ]);

        $this->assertNotNull($this->profileVerifiedAt($user['id']));

        $this->assertSame(1, db()->table('audit_logs')
            ->where('action', 'identity.email_verified')
            ->countAllResults());

        // The repeat POST is the generic single-use rejection: no
        // second audit, no state drift.
        $again = $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $rawToken,
        ]);

        $again->assertRedirect();

        $this->assertSame(1, db()->table('audit_logs')
            ->where('action', 'identity.email_verified')
            ->countAllResults());
        $this->assertNotNull($this->profileVerifiedAt($user['id']));
    }

    public function testGetPrefetchStaysSideEffectFree(): void
    {
        // F15-T04 (the FM-ST-04 contract restated for this batch): GET
        // NEVER consumes — twice is the scanner/prefetcher shape.
        $user     = $this->registerUser('f15-t04@example.test', 'f15-t04-user');
        $rawToken = $this->tokenFromEmail(0);

        $this->get('auth/verify?token=' . $rawToken)->assertOK();
        $this->get('auth/verify?token=' . $rawToken)->assertOK();

        $this->seeInDatabase('identity_tokens', [
            'token_hash'  => IdentityTokenPolicy::hashOf($rawToken),
            'consumed_at' => null,
        ]);
        $this->assertNull($this->profileVerifiedAt($user['id']));

        $confirm = $this->withHeaders($this->csrfHeader())->post('auth/verify', [
            'token' => $rawToken,
        ]);

        $confirm->assertRedirect();
        $this->assertNotNull($this->profileVerifiedAt($user['id']));
    }

    public function testInvalidTokenResponsesRemainIndistinguishable(): void
    {
        // F15-T05: garbage, expired, wrong-purpose, superseded and
        // already-consumed candidates share the ONE generic rejection —
        // zero state change anywhere.
        $user = $this->registerUser('f15-t05@example.test', 'f15-t05-user');

        $garbage      = IdentityTokenPolicy::generateRawToken();

        // PM-RIDER-03 (S1): the pending anchor holds ONE pending
        // email_verify row per user — the registration's own pending row
        // is swept first (the issue path's own deletePending discipline,
        // anchored in the schema now), then each same-purpose candidate
        // shape is staged, swept, then the next. The wrong-purpose row
        // coexists (different anchor key); the consumed row's anchor is
        // NULL.
        db()->table('identity_tokens')
            ->where('user_id', $user['id'])
            ->where('purpose', IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY)
            ->where('consumed_at', null)
            ->delete();
        $wrongPurpose = $this->stagePendingToken($user['id'], '+1 day', IdentityTokenPolicy::PURPOSE_PASSWORD_RESET);

        $consumed = $this->stagePendingToken($user['id']);
        db()->table('identity_tokens')
            ->where('token_hash', IdentityTokenPolicy::hashOf($consumed))
            ->update(['consumed_at' => date('Y-m-d H:i:s')]);

        $expired = $this->stagePendingToken($user['id'], '-1 second');
        db()->table('identity_tokens')
            ->where('token_hash', IdentityTokenPolicy::hashOf($expired))
            ->delete();

        // The superseded candidate: staged, then swept by the issue path.
        $superseded = $this->stagePendingToken($user['id']);
        db()->table('identity_tokens')
            ->where('token_hash', IdentityTokenPolicy::hashOf($superseded))
            ->delete();

        $targets = [];

        foreach ([$garbage, $expired, $wrongPurpose, $superseded, $consumed] as $candidate) {
            $response = $this->withHeaders($this->csrfHeader())->post('auth/verify', [
                'token' => $candidate,
            ]);

            $response->assertRedirect();
            $targets[] = (string) $response->getRedirectUrl();
        }

        $this->assertCount(1, array_unique($targets), 'every invalid class lands on the ONE generic redirect target');

        // Zero new mutation: the profile and the audit stay untouched,
        // the registered user's own pending token stays unconsumed, and
        // the ONLY consumed email_verify row is the one staged above.
        $this->assertNull($this->profileVerifiedAt($user['id']));
        $this->assertSame(0, db()->table('audit_logs')
            ->where('action', 'identity.email_verified')
            ->countAllResults());

        $rows = db()->table('identity_tokens')
            ->where('user_id', $user['id'])
            ->where('purpose', IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY)
            ->get()
            ->getResultArray();

        $stamped = array_filter($rows, static fn (array $row): bool => $row['consumed_at'] !== null);

        $this->assertSame(1, count($stamped), 'exactly the ONE pre-staged consumed row — no new consumption');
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

        $this->assertNotNull($row, 'registration must create the Shield users row');

        return ['id' => (int) $row['id']];
    }

    private function tokenFromEmail(int $index): string
    {
        $body  = $this->email->sent[$index]['body'];
        $found = preg_match('/token=([0-9a-f]{64})/', $body, $matches);

        $this->assertSame(1, $found, 'verification email must carry the raw token in its link');

        return $matches[1];
    }

    /**
     * Stages a pending identity_tokens row directly (the expired-token
     * convention of the flow lanes); returns the RAW token.
     *
     * @param non-empty-string $modifier applied to the current time
     */
    private function stagePendingToken(
        int $userId,
        string $modifier = '+1 day',
        string $purpose = IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY,
    ): string {
        $raw = IdentityTokenPolicy::generateRawToken();

        db()->table('identity_tokens')->insert([
            'user_id'    => $userId,
            'purpose'    => $purpose,
            'token_hash' => IdentityTokenPolicy::hashOf($raw),
            'expires_at' => date('Y-m-d H:i:s', strtotime($modifier)),
            'consumed_at' => null,
        ]);

        return $raw;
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

    /**
     * The F15-T01 failure seam: delegates the read/append path, throws
     * from update() ONLY — the exact persistence step the invariant
     * guards. Anonymous on purpose: zero new support files.
     */
    private function failingProfileRepository(): UserProfileRepositoryInterface
    {
        return new class (IdentityServices::userProfileRepository()) implements UserProfileRepositoryInterface {
            public function __construct(private readonly UserProfileRepositoryInterface $inner)
            {
            }

            public function findByUserId(int $userId): ?UserProfile
            {
                return $this->inner->findByUserId($userId);
            }

            public function add(UserProfile $profile): UserProfile
            {
                return $this->inner->add($profile);
            }

            public function update(UserProfile $profile): void
            {
                throw new RuntimeException('injected profile persistence failure (F15-T01)');
            }
        };
    }

    /**
     * The command seam: the controller resolves the module service
     * fresh, so the injection point is the command constructor.
     */
    private function buildCommand(UserProfileRepositoryInterface $profiles): VerifyEmail
    {
        return new VerifyEmail(
            IdentityServices::identityTokenRepository(),
            $profiles,
            IdentityServices::databaseProvider(),
            service('auditWriter'),
            service('clock'),
        );
    }
}
