<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Identity;

use Modules\Identity\Application\Commands\VerifyEmail;
use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Domain\Entities\UserProfile;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Modules\Identity\Infrastructure\DatabaseProvider;
use Tests\Support\Identity\FixedClock;
use Tests\Support\Identity\InMemoryIdentityTokenRepository;
use Tests\Support\Identity\InMemoryUserProfileRepository;
use Tests\Support\License\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * AUTH-002 token-policy unit lane: the acceptance criteria
 * "token memiliki masa berlaku, hanya dapat dipakai sesuai policy, dan
 * tidak disimpan dalam bentuk plaintext yang dapat dibaca" are proven at
 * the domain/command level — the feature lanes (EmailVerificationFlow /
 * EmailVerificationAtomicity / ResetPasswordFlow) prove the same gates
 * over the real SQL repository, the real Shield user store and the real
 * HTTP surface. FM-ST-15 note: the command's mutation phase is
 * transactional now, so the constructions below pass the REAL
 * DatabaseProvider (the testing env resolves the default group onto
 * the shared SQLite connection); the domain assertions stay InMemory.
 *
 * @covers PRD AUTH-002
 */
final class IdentityTokenPolicyTest extends TestCase
{
    private InMemoryIdentityTokenRepository $tokens;

    private FixedClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tokens = new InMemoryIdentityTokenRepository();
        $this->clock  = new FixedClock('2026-12-20 12:00:00');
    }

    public function testRawTokenIsHighEntropyUrlSafeHex(): void
    {
        $raw = IdentityTokenPolicy::generateRawToken();

        $this->assertSame(64, strlen($raw));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $raw);

        $second = IdentityTokenPolicy::generateRawToken();

        $this->assertNotSame($raw, $second);
    }

    public function testTokenIsStoredHashedNeverPlaintext(): void
    {
        $raw = IdentityTokenPolicy::generateRawToken();

        $row = $this->issueRow($raw, IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY, '+1 day');

        // AUTH-002: at rest there is the SHA-256 — never the raw value.
        $this->assertSame(IdentityTokenPolicy::hashOf($raw), $row->tokenHash);
        $this->assertNotSame($raw, $row->tokenHash);
        $this->assertSame(hash('sha256', $raw), $row->tokenHash);
    }

    public function testPolicyTtlsPerPurpose(): void
    {
        $this->assertSame(86400, IdentityTokenPolicy::ttlFor(IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY));
        $this->assertSame(3600, IdentityTokenPolicy::ttlFor(IdentityTokenPolicy::PURPOSE_PASSWORD_RESET));
        $this->assertSame('24 hour(s)', IdentityTokenPolicy::ttlLabel(IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY));
        $this->assertSame('1 hour(s)', IdentityTokenPolicy::ttlLabel(IdentityTokenPolicy::PURPOSE_PASSWORD_RESET));
    }

    public function testVerificationConsumesTokenAndMarksProfileExactlyOnce(): void
    {
        $raw    = IdentityTokenPolicy::generateRawToken();
        $row    = $this->issueRow($raw, IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY, '+1 day');

        $profiles = new InMemoryUserProfileRepository();
        $profiles->add(UserProfile::newForUser($row->userId));
        $audit    = new SpyAuditWriter();
        $command  = new VerifyEmail($this->tokens, $profiles, new DatabaseProvider(), $audit, $this->clock);

        $this->assertTrue($command->handle($raw));
        $this->assertNotNull($profiles->rows[$row->userId]->emailVerifiedAt);
        $this->assertSame('2026-12-20 12:00:00', $profiles->rows[$row->userId]->emailVerifiedAt);
        $this->assertSame(7, $audit->targetIdsFor('identity.email_verified')[0] ?? null);

        // Single use: the same token CANNOT verify again, and the state
        // it produced stays untouched (idempotent second call, false).
        $this->assertFalse($command->handle($raw));
    }

    public function testExpiredVerificationTokenIsRejected(): void
    {
        $raw = IdentityTokenPolicy::generateRawToken();

        // Issued "yesterday" relative to the fixed clock → expired.
        $this->issueRow($raw, IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY, '-1 second');

        $command = $this->buildVerifyCommand();

        $this->assertFalse($command->handle($raw));
    }

    public function testGarbageAndCrossPurposeTokensAreRejected(): void
    {
        $raw  = IdentityTokenPolicy::generateRawToken();
        $this->issueRow($raw, IdentityTokenPolicy::PURPOSE_PASSWORD_RESET, '+1 hour');

        $command = $this->buildVerifyCommand();

        // Unknown hash.
        $this->assertFalse($command->handle(IdentityTokenPolicy::generateRawToken()));
        // A password_reset token is NOT an email_verify token.
        $this->assertFalse($command->handle($raw));
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * @param non-empty-string $modifier applied to the fixed clock
     */
    private function issueRow(string $rawToken, string $purpose, string $modifier): IdentityToken
    {
        $token            = new IdentityToken();
        $token->userId    = 7;
        $token->purpose   = $purpose;
        $token->tokenHash = IdentityTokenPolicy::hashOf($rawToken);
        $token->expiresAt = $this->clock->now()->modify($modifier)->format('Y-m-d H:i:s');

        return $this->tokens->add($token);
    }

    private function buildVerifyCommand(): VerifyEmail
    {
        $profiles = new InMemoryUserProfileRepository();
        $profiles->add(UserProfile::newForUser(7));

        return new VerifyEmail($this->tokens, $profiles, new DatabaseProvider(), new SpyAuditWriter(), $this->clock);
    }
}
