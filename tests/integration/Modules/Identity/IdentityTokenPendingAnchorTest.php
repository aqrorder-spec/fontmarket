<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Identity;

use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Domain\Exceptions\IdentityTokenAlreadyPending;
use Modules\Identity\Infrastructure\Repositories\DatabaseIdentityTokenRepository;
use Modules\Identity\Infrastructure\Models\IdentityTokenModel;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM-RIDER-03 (PM-AUD-05 §2.4, 2027-01-02): the identity_tokens PENDING
 * anchor — the ledger sweep's one schema-carrying item (S1), the CRE-01
 * recipe. The original key set promised "at most one PENDING row per
 * (user, purpose) is enforced by the issue path" — a promise with no
 * anchor: the concurrent-issue note (§2.4) is now IN the database, and
 * the issue paths classify the collision into the typed refusal.
 *
 *   - a second PENDING row for the same (user, purpose) is refused by
 *     the ANCHOR, answering the typed IdentityTokenAlreadyPending (the
 *     repository's own re-read is the verification);
 *   - CONSUMED rows never collide (NULL anchors — history preserved
 *     exactly as before; the retention owner-note untouched);
 *   - the migration is idempotent by introspection (the CRE-01 lesson).
 *
 * The real-engine two-connection race lane rides the mysql-concurrency
 * family (IdentityTokenIssueRaceTest, env-gated).
 *
 * @covers AUTH-002 PM5 §2.4
 */
final class IdentityTokenPendingAnchorTest extends TestCase
{
    private DatabaseIdentityTokenRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        // identity_tokens.user_id is FK-bound to users — stage the
        // principals (the users table already carries the testing email
        // column the shared schema plants).
        foreach ([9101, 9102, 9103, 9104] as $userId) {
            $exists = db()->table('users')->select('id')->where('id', $userId)->limit(1)->get()->getRowArray();

            if ($exists === null) {
                db()->table('users')->insert([
                    'id'       => $userId,
                    'username' => 'anchor-' . $userId,
                ]);
            }
        }

        $this->repository = new DatabaseIdentityTokenRepository(new IdentityTokenModel());
    }

    protected function tearDown(): void
    {
        if (Table::exists('identity_tokens')) {
            Table::clear('identity_tokens');
        }

        parent::tearDown();
    }

    public function testASecondPendingRowForOneUserPurposeIsRefusedByTheAnchor(): void
    {
        $this->repository->add($this->token(9101, 'password_reset', 'a' . str_repeat('0', 63)));

        try {
            $this->repository->add($this->token(9101, 'password_reset', 'b' . str_repeat('0', 63)));
            self::fail('The anchor must refuse the second pending row.');
        } catch (IdentityTokenAlreadyPending $refused) {
            self::assertStringContainsString('password_reset', $refused->getMessage());
            self::assertStringContainsString('9101', $refused->getMessage());
        }

        $pending = db()->table('identity_tokens')
            ->where('user_id', 9101)
            ->where('purpose', 'password_reset')
            ->where('consumed_at', null)
            ->countAllResults();

        self::assertSame(1, $pending, 'PM5 §2.4: exactly one pending row — the anchor holds.');
    }

    public function testConsumedRowsNeverCollideWithANewPendingRow(): void
    {
        $consumed = $this->token(9102, 'email_verify', 'c' . str_repeat('0', 63));
        $consumed->consumedAt = '2026-12-20 10:00:00';

        $this->repository->add($consumed);

        // History's anchor is NULL — a fresh pending row for the same
        // (user, purpose) lands (the retention note stays untouched:
        // consumed rows accumulate exactly as before).
        $stored = $this->repository->add($this->token(9102, 'email_verify', 'd' . str_repeat('0', 63)));

        self::assertNotNull($stored->id);

        $rows = db()->table('identity_tokens')->where('user_id', 9102)->where('purpose', 'email_verify')->countAllResults();

        self::assertSame(2, $rows, 'One consumed row + one pending row — history preserved, one pending.');
    }

    public function testThePendingAnchorColumnExistsAndCarriesTheKey(): void
    {
        $this->repository->add($this->token(9103, 'password_reset', 'e' . str_repeat('0', 63)));

        $row = db()->table('identity_tokens')
            ->select('pending_token_key, consumed_at')
            ->where('user_id', 9103)
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertSame('9103:password_reset', $row['pending_token_key'], 'The generated column carries the (user, purpose) key for a pending row.');
        self::assertNull($row['consumed_at']);
    }

    public function testTheMigrationIsIdempotentByIntrospection(): void
    {
        // The shared schema already ran it; running it AGAIN must be a
        // no-op (the CRE-01 introspection guards, never a history row).
        (new \Modules\Identity\Database\Migrations\AddIdentityTokenPendingAnchor())->up();
        (new \Modules\Identity\Database\Migrations\AddIdentityTokenPendingAnchor())->up();

        // table_xinfo sees generated columns (CI4's fieldExists/table_info
        // shape HIDES them — the observed trap the migration guards around).
        $xColumns = array_column(
            db()->query('PRAGMA table_xinfo(' . db()->protectIdentifiers(db()->DBPrefix . 'identity_tokens') . ')')->getResultArray(),
            'name',
        );

        self::assertCount(1, array_keys($xColumns, 'pending_token_key'), 'The generated column exists exactly once (no double-add).');

        $this->repository->add($this->token(9104, 'password_reset', 'f' . str_repeat('0', 63)));

        $pending = db()->table('identity_tokens')->where('user_id', 9104)->countAllResults();

        self::assertSame(1, $pending, 'The anchor still enforces after the idempotent re-runs.');
    }

    // ----------------------------------------------------------------

    private function token(int $userId, string $purpose, string $hash): IdentityToken
    {
        $token            = new IdentityToken();
        $token->userId    = $userId;
        $token->purpose   = $purpose;
        $token->tokenHash = $hash;
        $token->expiresAt = '2027-01-03 10:00:00';
        $token->consumedAt = null;

        return $token;
    }
}
