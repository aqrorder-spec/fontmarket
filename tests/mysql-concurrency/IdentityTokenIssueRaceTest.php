<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM-RIDER-03 (PM-AUD-05 §2.4, 2027-01-02): the pending-anchor race lane
 * on the REAL engine — the ledger sweep's one schema-carrying item (S1).
 *
 * Two RequestPasswordReset for ONE user, released together by the
 * startGate (no pending row): both deletePending sweeps answer free,
 * both inserts race on the pending_token_key anchor. Exactly ONE
 * pending row lands; the loser answers the typed
 * IdentityTokenAlreadyPending inside the command (log + the generic
 * silent outcome — the surface's own no-enumeration posture); never a
 * raw 1062 nor a framework 500.
 *
 * ENV-GATED like the whole lane family.
 *
 * @covers AUTH-002 PM5 §2.4
 */
final class IdentityTokenIssueRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoRacingResetRequestsLandOnePendingRowAndBothAnswerGenerically(): void
    {
        $email = 'race-reset-' . substr(uniqid('', true), 0, 16) . '@example.test';

        $users = new \Modules\Identity\Infrastructure\ShieldUserRepository();
        $userId = $users->createUser(
            $email,
            'race-reset-' . substr(uniqid('', true), 0, 16),
            'stage-passphrase-00',
        );

        $gate = $this->marker('identity-reset-gate');
        @unlink($gate);

        $first  = $this->spawnChild('identity-request-reset', ['email' => $email, 'startGate' => $gate]);
        $second = $this->spawnChild('identity-request-reset', ['email' => $email, 'startGate' => $gate]);

        // The start gate: both children hold at the barrier until the
        // parent releases them together (the creator-submit lane's
        // coordinator).
        touch($gate);

        $outFirst  = $this->awaitChild($first, 'first');
        $outSecond = $this->awaitChild($second, 'second');

        $this->assertTrue($outFirst['ok'] === true, 'first child failed (a typed refusal must NEVER surface as a failure): ' . json_encode($outFirst));
        $this->assertTrue($outSecond['ok'] === true, 'second child failed (the concurrent issue is the generic silent outcome): ' . json_encode($outSecond));

        $pending = $this->countRows('identity_tokens', [
            'user_id'    => $userId,
            'purpose'    => 'password_reset',
            'consumed_at' => null,
        ]);

        $this->assertSame(1, $pending, 'PM5 §2.4: the anchor leaves exactly ONE pending row for (user, purpose).');
    }
}
