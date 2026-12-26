<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Modules\Identity\Domain\IdentityTokenPolicy;
use Modules\Identity\Infrastructure\ShieldUserRepository;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * FM-ST-03 (storefront re-audit 2026-12-26): serialized password-reset
 * evidence against the REAL migrated MySQL 8.4 schema with INDEPENDENT
 * child processes (one CI4 boot + one MySQL connection each) driving the
 * REAL ResetPassword command — never mocks, never SQLite.
 *
 * R1 — two parallel requests carrying the SAME valid token with DIFFERENT
 * new passwords: exactly ONE handle() succeeds; the token row is consumed
 * exactly once; the PERSISTED password (auth_identities.secret2, type
 * email_password — the exact row findByCredentials reads and login
 * verifies) is the SUCCESSFUL request's password, while the failed
 * request's password is never persisted; exactly one
 * identity.password_reset_completed audit row.
 *
 * The pre-fix ordering (password persisted BEFORE the atomic consumption)
 * let the loser's write win the row — this lane asserts the invariant,
 * not a timing artifact.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers FM-ST-03
 */
final class ResetPasswordConcurrencyTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoParallelResetsSerializeToExactlyOneWinner(): void
    {
        // Stage the user through the REAL Shield seam (users +
        // auth_identities rows exactly as registration creates them).
        $email = 'conc-reset-' . substr(uniqid('', true), 0, 16) . '@example.test';

        $users   = new ShieldUserRepository();
        $userId = $users->createUser(
            $email,
            'conc-reset-' . substr(uniqid('', true), 0, 16),
            'stage-passphrase-00',
        );

        $rawToken = IdentityTokenPolicy::generateRawToken();

        db()->table('identity_tokens')->insert([
            'user_id'    => $userId,
            'purpose'    => IdentityTokenPolicy::PURPOSE_PASSWORD_RESET,
            'token_hash' => IdentityTokenPolicy::hashOf($rawToken),
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'consumed_at' => null,
        ]);

        $passwordA = 'parallel-passphrase-1';
        $passwordB = 'parallel-passphrase-2';

        $childA = $this->spawnChild('reset', [
            'email'       => $email,
            'token'       => $rawToken,
            'newPassword' => $passwordA,
        ]);
        $childB = $this->spawnChild('reset', [
            'email'       => $email,
            'token'       => $rawToken,
            'newPassword' => $passwordB,
        ]);

        $outA = $this->awaitChild($childA, 'R1 reset A');
        $outB = $this->awaitChild($childB, 'R1 reset B');

        $this->assertTrue($outA['ok'] === true, 'R1 reset A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'R1 reset B failed: ' . json_encode($outB));

        // EXACTLY ONE of the two parallel requests wins.
        $winners = [$outA['changed'] === true, $outB['changed'] === true];

        $this->assertSame(1, count(array_keys($winners, true)), 'exactly one parallel reset succeeds');

        $winnerPassword = $outA['changed'] ? $passwordA : $passwordB;
        $loserPassword  = $outA['changed'] ? $passwordB : $passwordA;

        // The one-time token is consumed (the row survives, stamped).
        $row = db()->table('identity_tokens')
            ->where('token_hash', IdentityTokenPolicy::hashOf($rawToken))
            ->get()->getRowArray();

        $this->assertNotNull($row, 'the token row survives consumption');
        $this->assertNotNull($row['consumed_at'], 'the one-time token is consumed');

        // The FM-ST-03 invariant: the PERSISTED password is the WINNER's —
        // read from the exact row login verifies (email_password identity).
        $identity = db()->table('auth_identities')
            ->where('user_id', $userId)
            ->where('type', 'email_password')
            ->get()->getRowArray();

        $this->assertNotNull($identity, 'the Shield email_password identity exists');
        $this->assertTrue(
            password_verify($winnerPassword, (string) $identity['secret2']),
            'the final password is the successful request\'s password',
        );
        $this->assertFalse(
            password_verify($loserPassword, (string) $identity['secret2']),
            'the failed request\'s password is never the persisted one',
        );

        // Exactly one completed audit row for the whole race.
        $this->assertSame(1, db()->table('audit_logs')
            ->where('action', 'identity.password_reset_completed')
            ->countAllResults());
    }
}
