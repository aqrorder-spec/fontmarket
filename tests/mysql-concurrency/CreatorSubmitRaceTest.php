<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-CRE-01, PROVEN): a first-time applicant's two
 * concurrent submits leave exactly ONE application row — the duplicate
 * race is anchored in the DATABASE (open_user_id generated column +
 * UNIQUE), the loser answers the TYPED pending refusal (never a database
 * error, never a 500).
 *
 * Before the anchor the only guard was the findLatestByUserId
 * check-then-insert window: both children read no-prior-row and both
 * inserts landed (observed as the audit's duplicate pending rows).
 *
 * @covers PM5-CRE-01
 */
final class CreatorSubmitRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoConnectionsSubmittingAtOnceLeaveOneRow(): void
    {
        $applicantId = $this->stageShieldUser('pm5cre1_');

        // The start gate: both children boot, wait for the gate, THEN hit
        // the check-then-insert window together (deterministic overlap).
        $gate = $this->marker('creator-submit-start');

        $first  = $this->spawnChild('creator-submit', ['userId' => $applicantId, 'displayName' => 'Race Foundry A', 'startGate' => $gate]);
        $second = $this->spawnChild('creator-submit', ['userId' => $applicantId, 'displayName' => 'Race Foundry B', 'startGate' => $gate]);

        // Give both children time to boot + reach the gate (CI4 boot ~1 s).
        sleep(2);

        touch($gate);

        $outcomes = [$this->awaitChild($first, 'submit A'), $this->awaitChild($second, 'submit B')];

        // Exactly one child stores the application.
        $stored = array_filter($outcomes, static fn (array $outcome): bool => ($outcome['stored'] ?? false) === true);
        self::assertSame(
            1,
            count($stored),
            'PM5-CRE-01: exactly one concurrent submit stores the row: ' . json_encode($outcomes, JSON_UNESCAPED_SLASHES),
        );

        // The loser is refused TYPED (the pending RuntimeException — never
        // a raw database error).
        $raced = array_filter($outcomes, static fn (array $outcome): bool => ($outcome['raced'] ?? false) === true);
        self::assertSame(
            1,
            count($raced),
            'the loser answers the typed pending refusal: ' . json_encode($outcomes, JSON_UNESCAPED_SLASHES),
        );
        self::assertStringContainsString(
            'already pending',
            (string) ($raced[array_key_first($raced)]['reason'] ?? ''),
            'the refusal is the pending vocabulary the command already speaks.',
        );

        // The database agrees: one row, one outbox event, one audit row.
        self::assertSame(1, $this->countRows('creator_applications', ['user_id' => $applicantId]));
        self::assertSame('submitted', (string) db()->table('creator_applications')->select('status')->where('user_id', $applicantId)->get()->getRowArray()['status']);
        self::assertSame(1, $this->countRows('outbox_events', ['event_name' => 'creator.application_submitted']));
        self::assertSame(1, $this->countRows('audit_logs', ['action' => 'creator.application_submitted']));
    }

    /**
     * A real Shield user (the actor the child resolves through
     * ActorContextFactory::forUserId — groups included).
     */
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

        return (int) $users->getInsertID();
    }
}
