<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Tx;

use Common\Tx\AtomicTransaction;
use Common\Tx\TransactionFailure;
use Tests\Support\TestCase;

/**
 * AtomicTransaction contract (audit TXN-001, wave 3; ADR-0029).
 *
 * Lanes (stub connection for the transaction-mechanics arms — a real
 * connection cannot deterministically refuse a begin/commit; the real
 * SQLite connection for the genuine paths):
 *   1. happy path — begin -> effects -> commit true: closure result
 *      returned, rollback never invoked;
 *   2. notOpened — transBegin false: typed notOpened, commit never
 *      attempted;
 *   3. effects throw — rollback invoked, the ORIGINAL exception surfaces
 *      (same instance: domain exception types are never masked);
 *   4. silentFailure — transStatus false after clean closure: rollback +
 *      typed silentFailure, commit never attempted;
 *   5. commitRefused — transCommit false: rollback + typed
 *      commitRefused;
 *   6. commitAmbiguous — transCommit throws: typed commitAmbiguous with
 *      the cause chained, rollback NOT claimed (never claim a rollback
 *      for a commit that may have landed);
 *   7. real connection — an effects insert commits durably; an effects
 *      exception leaves NOTHING persisted after the rollback.
 *
 * @covers \Common\Tx\AtomicTransaction
 * @covers \Common\Tx\TransactionFailure
 */
final class AtomicTransactionTest extends TestCase
{
    public function testHappyPathReturnsClosureResult(): void
    {
        $stub = StubConnection::make();

        $result = AtomicTransaction::run('ctx#1', static fn (): string => 'committed-value', $stub);

        $this->assertSame('committed-value', $result);
        $this->assertTrue($stub->began);
        $this->assertTrue($stub->committed);
        $this->assertFalse($stub->rolledBack);
    }

    public function testRefusedBeginSurfacesTypedNotOpened(): void
    {
        $stub = StubConnection::make(beginResult: false);

        try {
            AtomicTransaction::run('ctx#2', static fn (): string => 'never', $stub);
            $this->fail('TransactionFailure::notOpened was not thrown.');
        } catch (TransactionFailure $failure) {
            $this->assertSame('ctx#2', $failure->transactionContext);
            $this->assertStringContainsString('could not be opened', $failure->getMessage());
            $this->assertFalse($stub->committed, 'a refused begin must never attempt a commit');
            $this->assertFalse($stub->rolledBack);
        }
    }

    public function testEffectsFailureRethrowsTheOriginalExceptionAfterRollback(): void
    {
        $stub    = StubConnection::make();
        $original = new \DomainException('domain-guard-refused');

        try {
            AtomicTransaction::run(
                'ctx#3',
                static function () use ($original): never {
                    throw $original;
                },
                $stub,
            );
            $this->fail('the original exception was not surfaced.');
        } catch (\DomainException $surfaced) {
            $this->assertSame($original, $surfaced, 'the ORIGINAL exception instance must surface, not a wrapper');
            $this->assertTrue($stub->rolledBack, 'an effects failure must roll the boundary back');
            $this->assertFalse($stub->committed, 'an effects failure must never commit');
        }
    }

    public function testFlaggedTransactionNeverCommitsButFailsTyped(): void
    {
        $stub = StubConnection::make(statusResult: false);

        try {
            AtomicTransaction::run('ctx#4', static fn (): string => 'silent', $stub);
            $this->fail('TransactionFailure::silentFailure was not thrown.');
        } catch (TransactionFailure $failure) {
            $this->assertSame('ctx#4', $failure->transactionContext);
            $this->assertStringContainsString('failed silently', $failure->getMessage());
            $this->assertTrue($stub->rolledBack, 'a flagged transaction must be rolled back');
            $this->assertFalse($stub->committed, 'a flagged transaction must never be committed');
        }
    }

    public function testRefusedCommitSurfacesTypedCommitRefused(): void
    {
        $stub = StubConnection::make(commitResult: false);

        try {
            AtomicTransaction::run('ctx#5', static fn (): string => 'refused', $stub);
            $this->fail('TransactionFailure::commitRefused was not thrown.');
        } catch (TransactionFailure $failure) {
            $this->assertSame('ctx#5', $failure->transactionContext);
            $this->assertStringContainsString('not committed', $failure->getMessage());
            $this->assertTrue($stub->rolledBack, 'a refused commit closes the boundary');
        }
    }

    public function testThrownCommitSurfacesTypedAmbiguousWithoutRollbackClaim(): void
    {
        $cause = new \RuntimeException('connection dropped mid-commit');
        $stub  = StubConnection::make(commitException: $cause);

        try {
            AtomicTransaction::run('ctx#6', static fn (): string => 'ambiguous', $stub);
            $this->fail('TransactionFailure::commitAmbiguous was not thrown.');
        } catch (TransactionFailure $failure) {
            $this->assertSame('ctx#6', $failure->transactionContext);
            $this->assertStringContainsString('ambiguous', $failure->getMessage());
            $this->assertSame($cause, $failure->cause(), 'the commit-phase cause stays chained');
            $this->assertFalse($stub->rolledBack, 'a thrown commit is never claimed rolled back');
        }
    }

    public function testRealBoundaryCommitsTheEffects(): void
    {
        $db = db_connect();

        $db->table('outbox_events')->where('event_id', 'TXN-TEST-1')->delete();

        $result = AtomicTransaction::run(
            'outbox_events#probe',
            fn (): string => $db->table('outbox_events')->insert($this->probeRow('TXN-TEST-1', 'probe.committed')) ? 'inserted' : 'failed',
        );

        $this->assertSame('inserted', $result);
        $this->assertNotNull($db->table('outbox_events')->where('event_id', 'TXN-TEST-1')->get()->getRow());

        $db->table('outbox_events')->where('event_id', 'TXN-TEST-1')->delete();
    }

    public function testRealBoundaryRollsBackEverythingOnEffectsFailure(): void
    {
        $db = db_connect();

        $db->table('outbox_events')->where('event_id', 'TXN-TEST-2')->delete();

        try {
            AtomicTransaction::run(
                'outbox_events#probe',
                function () use ($db): void {
                    $db->table('outbox_events')->insert($this->probeRow('TXN-TEST-2', 'probe.rolled-back'));

                    throw new \DomainException('probe-failure');
                },
            );
            $this->fail('the effects exception was not surfaced.');
        } catch (\DomainException) {
            // expected: the original exception surfaced after rollback
        }

        $this->assertNull(
            $db->table('outbox_events')->where('event_id', 'TXN-TEST-2')->get()->getRow(),
            'the rolled-back insert must leave nothing persisted',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function probeRow(string $eventId, string $eventName): array
    {
        return [
            'event_id'        => $eventId,
            'event_name'      => $eventName,
            'aggregate_id'    => '1',
            'occurred_at'     => '2026-12-23 00:00:00',
            'source_module'   => 'probe',
            'schema_version'  => 1,
            'payload'         => '{}',
            'status'          => 'pending',
            'attempts'        => 0,
            'next_attempt_at' => null,
            'last_error'      => null,
            'created_at'      => '2026-12-23 00:00:00',
            'updated_at'      => '2026-12-23 00:00:00',
        ];
    }
}

/**
 * Deterministic transaction-mechanics stub: a real SQLite3 connection
 * subclass whose begin/commit/rollback/status arms are scripted — the
 * mechanics under test are the BaseConnection methods themselves, which
 * no real driver can be coaxed into refusing deterministically.
 *
 * @internal
 */
final class StubConnection extends \CodeIgniter\Database\SQLite3\Connection
{
    public bool $began = false;
    public bool $committed = false;
    public bool $rolledBack = false;

    public function __construct(
        private readonly bool $beginResult = true,
        private readonly bool $commitResult = true,
        private readonly ?\Throwable $commitException = null,
        private readonly bool $statusResult = true,
    ) {
        parent::__construct([
            'database' => 'file::memory:?cache=shared',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => 'db_',
        ]);
    }

    public static function make(
        bool $beginResult = true,
        bool $commitResult = true,
        ?\Throwable $commitException = null,
        bool $statusResult = true,
    ): self {
        return new self($beginResult, $commitResult, $commitException, $statusResult);
    }

    public function transBegin(bool $testMode = false): bool
    {
        $this->began = true;

        return $this->beginResult;
    }

    public function transCommit(): bool
    {
        if ($this->commitException !== null) {
            throw $this->commitException;
        }

        $this->committed = true;

        return $this->commitResult;
    }

    public function transRollback(): bool
    {
        $this->rolledBack = true;

        return true;
    }

    public function transStatus(): bool
    {
        return $this->statusResult;
    }
}
