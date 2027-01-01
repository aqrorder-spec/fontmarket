<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Modules\Identity\Config\Services as IdentityServices;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * FM-ST-15 (STOREFRONT Batch F, work order 2026-12-26): single-use
 * email-verification serialization evidence against the REAL migrated
 * MySQL 8.4 schema with INDEPENDENT child processes (one CI4 boot + one
 * MySQL connection each) driving the REAL VerifyEmail command — never
 * mocks, never SQLite.
 *
 * F15-T06 — two parallel processes carrying the SAME valid token:
 * exactly ONE handle() succeeds; the token row is consumed exactly
 * once; the winner's profile stamp is committed; exactly one
 * identity.email_verified audit row exists; no partial state.
 *
 * The conditional consumption (WHERE consumed_at IS NULL) is already
 * the race-safe claim at the baseline; this lane locks the invariant
 * against the FM-ST-15 transaction refactor — the claim, the sweep,
 * the profile stamp and the audit now land in ONE serialized
 * transaction, and the loser must leave EVERY row untouched.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers FM-ST-15
 */
final class VerifyEmailConcurrencyTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();

        // CI-feedback (run 51966789497): the phpunit PARENT process never
        // runs a feature request, so the kernel's pre_system registrar
        // chain (the module Services::register() calls) has NOT fired
        // here — while the RegisterUser staging seam resolves
        // service('outbox'), which needs the Notification registrar.
        // Register the module services EXPLICITLY — the same registrar
        // call the standalone child scripts make at boot (settle_child.php:
        // the registries fire at pre_system in the web/spark entries only).
        // The env-gated skip happens inside parent::setUp() BEFORE this
        // line, so skipped lanes never reach it.
        \Config\Services::registerModules();
    }

    public function testTwoParallelVerificationsSerializeToExactlyOneWinner(): void
    {
        // Stage the user + profile through the REAL registration seam
        // (users + auth_identities + user_profiles rows exactly as
        // production creates them).
        $email = 'conc-verify-' . substr(uniqid('', true), 0, 16) . '@example.test';

        $userId = IdentityServices::registerUser()->handle(
            $email,
            'conc-verify-' . substr(uniqid('', true), 0, 16),
            'stage-passphrase-00',
        );

        $rawToken = IdentityTokenPolicy::generateRawToken();

        // PM-RIDER-03 (S1): the registration issued the user's pending
        // email_verify row; the anchor holds ONE per (user, purpose) —
        // sweep it before staging the lane's row (the issue path's own
        // deletePending discipline, anchored in the schema now).
        db()->table('identity_tokens')
            ->where('user_id', $userId)
            ->where('purpose', IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY)
            ->where('consumed_at', null)
            ->delete();

        db()->table('identity_tokens')->insert([
            'user_id'    => $userId,
            'purpose'    => IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY,
            'token_hash' => IdentityTokenPolicy::hashOf($rawToken),
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'consumed_at' => null,
        ]);

        $childA = $this->spawnChild('verify', ['token' => $rawToken]);
        $childB = $this->spawnChild('verify', ['token' => $rawToken]);

        $outA = $this->awaitChild($childA, 'F15-T06 verify A');
        $outB = $this->awaitChild($childB, 'F15-T06 verify B');

        $this->assertTrue($outA['ok'] === true, 'F15-T06 verify A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'F15-T06 verify B failed: ' . json_encode($outB));

        // EXACTLY ONE of the two parallel requests verifies.
        $winners = [$outA['verified'] === true, $outB['verified'] === true];

        $this->assertSame(1, count(array_keys($winners, true)), 'exactly one parallel verification succeeds');

        // The one-time token is consumed (the row survives, stamped).
        $row = db()->table('identity_tokens')
            ->where('token_hash', IdentityTokenPolicy::hashOf($rawToken))
            ->get()->getRowArray();

        $this->assertNotNull($row, 'the token row survives consumption');
        $this->assertNotNull($row['consumed_at'], 'the one-time token is consumed exactly once');

        // The winner's transaction committed the profile stamp.
        $profile = db()->table('user_profiles')->where('user_id', $userId)->get()->getRowArray();

        $this->assertNotNull($profile, 'the registration-seam profile row exists');
        $this->assertNotNull($profile['email_verified_at'], 'the winning transaction stamps the profile');

        // Exactly one success audit row for the whole race.
        $this->assertSame(1, db()->table('audit_logs')
            ->where('action', 'identity.email_verified')
            ->countAllResults());
    }
}
