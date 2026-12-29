<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-CRE-02): Creator's decision machine on the
 * REAL engine — the lanes the audit named missing.
 *
 * (a) the lockForUpdate HOLD: a second connection deciding the same
 *     application blocks on the InnoDB row lock and dies at the 2 s
 *     lock-wait timeout (the branch the SQLite lane can never reach);
 * (b) two deciders racing (approve × reject) on one application: exactly
 *     one decision lands, one creator.application_decided outbox row, one
 *     audit row — the loser is refused typed (InvalidApplicationState).
 *
 * @covers PM5-CRE-02
 */
final class CreatorDecisionRaceMySqlTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testLockForUpdateHoldsOnMysql(): void
    {
        $deciderId   = $this->stageShieldUser('pm5cre2dec_');
        $applicantId = $this->stageShieldUser('pm5cre2app_');
        $applicationId = $this->stageApplication($applicantId, 'under_review');

        $marker = $this->marker('creator-hold');

        $holder = $this->spawnChild('creator-hold', [
            'applicationId' => $applicationId,
            'seconds'       => 3,
            'markerPath'    => $marker,
        ]);

        $this->awaitMarker($marker, 'the lock holder owns the row', $holder);

        $racing = $this->spawnChild('creator-decide', [
            'deciderId'      => $deciderId,
            'applicationId'  => $applicationId,
            'to'            => 'approve',
            'lockWaitTimeout' => 2,
        ]);

        $outcome = $this->awaitChild($racing, 'racing decider');

        self::assertNotSame(
            true,
            ($outcome['decided'] ?? null) === true && ($outcome['raced'] ?? null) !== true,
            'the racing decision could NOT take the row from under the lock: ' . json_encode($outcome, JSON_UNESCAPED_SLASHES),
        );

        // Let the holder finish its hold + commit so its lock is RELEASED
        // before the teardown's DELETE (a killed connection's lock release
        // is not guaranteed to beat the teardown's 2 s timeout).
        $holderOutcome = $this->awaitChild($holder, 'lock holder');
        self::assertTrue(($holderOutcome['ok'] ?? false) === true, 'the holder released cleanly.');

        // The racing decider died at the 2 s lock-wait timeout (the engine's
        // refusal) or the derived typed failure — never a decision write.
        $row = db()->table('creator_applications')->where('id', $applicationId)->get()->getRowArray();

        self::assertSame('under_review', $row['status'], 'no decision landed while the lock was held.');
    }

    public function testTwoDecidersRacingLeaveOneDecision(): void
    {
        $firstDeciderId  = $this->stageShieldUser('pm5cre2a_');
        $secondDeciderId = $this->stageShieldUser('pm5cre2b_');
        $applicantId     = $this->stageShieldUser('pm5cre2c_');
        $applicationId   = $this->stageApplication($applicantId, 'under_review');

        $approve = $this->spawnChild('creator-decide', [
            'deciderId'     => $firstDeciderId,
            'applicationId' => $applicationId,
            'to'            => 'approve',
        ]);
        $reject = $this->spawnChild('creator-decide', [
            'deciderId'     => $secondDeciderId,
            'applicationId' => $applicationId,
            'to'            => 'reject',
        ]);

        $outcomes = [$this->awaitChild($approve, 'approver'), $this->awaitChild($reject, 'rejector')];

        $decided = array_filter($outcomes, static fn (array $outcome): bool => ($outcome['decided'] ?? false) === true);
        $raced   = array_filter($outcomes, static fn (array $outcome): bool => ($outcome['raced'] ?? false) === true);

        self::assertSame(
            1,
            count($decided),
            'PM5-CRE-02: exactly one decider lands the decision: ' . json_encode($outcomes, JSON_UNESCAPED_SLASHES),
        );
        self::assertSame(
            1,
            count($raced),
            'the loser answers the typed CAS refusal: ' . json_encode($outcomes, JSON_UNESCAPED_SLASHES),
        );

        // The database agrees: one decided row, one audit row; the
        // approval event rides the winner's ACTUAL decision (a rejected
        // winner appends no CreatorApproved event).
        $row = db()->table('creator_applications')->where('id', $applicationId)->get()->getRowArray();

        self::assertContains($row['status'], ['approved', 'rejected']);

        $final = $decided[array_key_first($decided)]['to'] ?? null;

        self::assertSame($final, $row['status'], 'the landed decision is the winner\'s, exactly as its outcome reported.');

        self::assertSame(
            $final === 'approved' ? 1 : 0,
            $this->countRows('outbox_events', ['event_name' => 'creator.application_approved']),
            'the approval event rides the winner\'s actual decision.',
        );
        self::assertSame(1, $this->countRows('audit_logs', ['action' => 'creator.application_decided']));
    }

    // ----------------------------------------------------------------
    // Staging helpers
    // ----------------------------------------------------------------

    private function stageShieldUser(string $prefix): int
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $prefix . $suffix,
            'email'    => $prefix . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);
        $user = $users->findById($users->getInsertID());

        // The deciders need the decision permission (moderator/admin).
        if (str_contains($prefix, 'dec') || str_contains($prefix, 'cre2a') || str_contains($prefix, 'cre2b')) {
            $user->addGroup('admin');
        }

        return (int) $users->getInsertID();
    }

    private function stageApplication(int $applicantId, string $status = 'submitted'): int
    {
        db()->table('creator_applications')->insert([
            'user_id'      => $applicantId,
            'display_name' => 'Race Foundry',
            'status'       => $status,
            'submitted_at' => date('Y-m-d H:i:s'),
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        return (int) db()->insertID();
    }
}
