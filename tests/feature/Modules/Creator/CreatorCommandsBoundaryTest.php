<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Creator;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Contracts\AuditWriterInterface;
use Modules\Creator\Application\SavePayoutProfile;
use Modules\Creator\Application\UpdateStore;
use Modules\Creator\Domain\Entities\CreatorPayoutProfile;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Domain\Exceptions\PayoutReAuthenticationRequired;
use Modules\Creator\Infrastructure\Repositories\CreatorPayoutProfileRepository;
use Modules\Creator\Infrastructure\Repositories\CreatorStoreRepository;
use RuntimeException;
use Tests\Support\Creator\CreatorTestDatabase;
use Tests\Support\Creator\FixedCredentialVerifier;
use Tests\Support\TestCase;

/**
 * PM-RIDER-01 (2026-12-30): the Creator commands' transaction and
 * credential boundaries, on the REAL repositories over the tests database.
 *
 * PM5-CRE-03 (the last two bare-transCommit commands): UpdateStore and
 * SavePayoutProfile now run their business write + audit row in ONE
 * AtomicTransaction — a failing audit write rolls the business row back
 * (the ADM-01 recipe's failure-injection lanes).
 *
 * PM5-CRE-04c: the payout save RE-AUTHENTICATES before any write — an
 * unconfirmed credential leaves zero rows and zero audit rows.
 *
 * PM5-CRE-04b: the payout ciphertext binds "<user_id>|<column>|" into the
 * plaintext — a column swap or a cross-user row replay fails at decrypt
 * (fail-closed, the tamper posture), while the legitimate round-trip
 * reads back exactly what was saved.
 *
 * @covers PM5-CRE-03 PM5-CRE-04b PM5-CRE-04c CRT-002 CRT-005
 */
final class CreatorCommandsBoundaryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Creator';

    private const OWNER = 37;

    private static bool $modulesRegistered = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$modulesRegistered) {
            \Config\Services::registerModules();
            self::$modulesRegistered = true;
        }

        CreatorTestDatabase::stage([self::OWNER, self::OWNER + 1, 909]);

        $config        = new \Config\Encryption();
        $config->key   = bin2hex(random_bytes(32));
        $encrypter     = (new \CodeIgniter\Encryption\Encryption($config))->initialize($config);

        \Config\Services::injectMock('encrypter', $encrypter);
    }

    protected function tearDown(): void
    {
        \Config\Services::resetSingle('encrypter');

        parent::tearDown();
    }

    public function testAFailedAuditRowRollsTheStoreCreationBack(): void
    {
        $update = new UpdateStore(new CreatorStoreRepository(), new ThrowingAuditWriter());

        try {
            $update->handle($this->actor(), self::OWNER, 'boundary-store', 'Boundary Foundry');
            self::fail('The failing audit write must roll the store creation back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        self::assertSame(0, db()->table('creator_stores')->where('user_id', self::OWNER)->countAllResults(), 'PM5-CRE-03: no store row lands when its audit row cannot.');
    }

    public function testAFailedAuditRowRollsTheStoreUpdateBack(): void
    {
        CreatorTestDatabase::store(self::OWNER, 'boundary-store');

        $update = new UpdateStore(new CreatorStoreRepository(), new ThrowingAuditWriter());

        try {
            $update->handle($this->actor(), self::OWNER, 'boundary-store', 'Renamed Foundry');
            self::fail('The failing audit write must roll the store update back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $row = db()->table('creator_stores')->select('display_name')->where('user_id', self::OWNER)->get()->getRowArray();
        self::assertSame('Foundry 37', $row['display_name'], 'PM5-CRE-03: the update arm leaves the stored profile untouched when its audit row cannot land.');
    }

    public function testAFailedAuditRowRollsThePayoutSaveBack(): void
    {
        $save = new SavePayoutProfile(new CreatorPayoutProfileRepository(), new ThrowingAuditWriter(), new FixedCredentialVerifier(true));

        try {
            $save->handle($this->actor(), self::OWNER, 'bank', 'Boundary Holder', '000123456789', 'confirmed-password');
            self::fail('The failing audit write must roll the payout save back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        self::assertSame(0, db()->table('creator_payout_profiles')->where('user_id', self::OWNER)->countAllResults(), 'PM5-CRE-03: no payout row lands when its audit row cannot.');
    }

    public function testAPayoutSaveWithoutAConfirmedCredentialWritesNothing(): void
    {
        $save = new SavePayoutProfile(new CreatorPayoutProfileRepository(), new AuditRecorder(), new FixedCredentialVerifier(false));

        try {
            $save->handle($this->actor(), self::OWNER, 'bank', 'Ghost Holder', '000123456789', 'wrong-password');
            self::fail('The unconfirmed credential must refuse the payout save.');
        } catch (PayoutReAuthenticationRequired $refused) {
            self::assertStringContainsString('Re-authentication is required', $refused->getMessage());
        }

        self::assertSame(0, db()->table('creator_payout_profiles')->where('user_id', self::OWNER)->countAllResults(), 'PM5-CRE-04c: a failed re-authentication writes NO payout row.');
    }

    public function testAPayoutProfileRoundTripsThroughTheBoundCiphertext(): void
    {
        $repository = new CreatorPayoutProfileRepository();

        $stored = $repository->save(new CreatorPayoutProfile(
            null,
            self::OWNER,
            'bank',
            'Roundtrip Holder',
            '000987654321',
            '888888',
            null,
            null,
        ));

        $read = $repository->findByUserId(self::OWNER);

        self::assertNotNull($read);
        self::assertSame($stored->id, $read->id);
        self::assertSame('Roundtrip Holder', $read->accountHolder);
        self::assertSame('000987654321', $read->accountNumber);
        self::assertSame('888888', $read->routingCode);
    }

    public function testAPayoutCiphertextColumnSwapIsRefusedAtRead(): void
    {
        $repository = new CreatorPayoutProfileRepository();

        $repository->save(new CreatorPayoutProfile(
            null,
            self::OWNER,
            'bank',
            'Swap Holder',
            '000111222333',
            null,
            null,
            null,
        ));

        $row = db()->table('creator_payout_profiles')->select('id, account_holder_enc, account_number_enc')->where('user_id', self::OWNER)->get()->getRowArray();

        // The attack: the account NUMBER ciphertext replayed into the
        // account HOLDER column (raw DB write access).
        db()->table('creator_payout_profiles')
            ->where('id', (int) $row['id'])
            ->update(['account_holder_enc' => $row['account_number_enc']]);

        try {
            $repository->findByUserId(self::OWNER);
            self::fail('A column-swapped ciphertext must fail at decrypt.');
        } catch (RuntimeException $refused) {
            self::assertStringContainsString('context binding', $refused->getMessage(), 'PM5-CRE-04b: the binding mismatch names the swap.');
        }
    }

    public function testAPayoutCiphertextRowReplayAcrossUsersIsRefusedAtRead(): void
    {
        $otherUser = self::OWNER + 1;

        $repository = new CreatorPayoutProfileRepository();

        $repository->save(new CreatorPayoutProfile(
            null,
            self::OWNER,
            'bank',
            'Victim Holder',
            '000444555666',
            null,
            null,
            null,
        ));

        // The attack: the VICTIM's ciphertexts replayed into ANOTHER user's
        // row (an older payout row replay under an attacker's DB write).
        $victim = db()->table('creator_payout_profiles')
            ->select('account_holder_enc, account_number_enc, routing_code_enc, payout_method')
            ->where('user_id', self::OWNER)
            ->get()
            ->getRowArray();

        db()->table('creator_payout_profiles')->insert([
            'user_id'            => $otherUser,
            'payout_method'      => $victim['payout_method'],
            'account_holder_enc' => $victim['account_holder_enc'],
            'account_number_enc' => $victim['account_number_enc'],
            'routing_code_enc'   => $victim['routing_code_enc'],
            'created_at'         => '2026-12-30 09:00:00',
            'updated_at'         => '2026-12-30 09:00:00',
        ]);

        try {
            $repository->findByUserId($otherUser);
            self::fail('A cross-user replayed ciphertext must fail at decrypt.');
        } catch (RuntimeException $refused) {
            self::assertStringContainsString('context binding', $refused->getMessage(), 'PM5-CRE-04b: the user half of the binding catches the replay.');
        }
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 §3.4): a note-less later decision PRESERVES the
     * stored decision_note (single-row history keeps the reviewer's earlier
     * context — it used to be nulled silently) and the CAS write stamps
     * updated_at (it used to stay stale).
     */
    public function testANoteLessLaterDecisionPreservesTheStoredNoteAndStampsUpdatedAt(): void
    {
        db()->table('creator_applications')->insert([
            'user_id'       => self::OWNER,
            'display_name'  => 'Decision Lane Foundry',
            'portfolio_url' => 'https://example.test/portfolio',
            'motivation'    => 'Boundary lane motivation.',
            'status'        => 'submitted',
            'submitted_at'  => '2026-12-30 09:00:00',
            'created_at'    => '2026-12-30 09:00:00',
            'updated_at'    => '2026-12-30 09:00:00',
        ]);

        $applicationId = (int) db()->insertID();

        $decide = \Modules\Creator\Config\Services::decideApplication();

        // First decision WITH a note.
        $decide->handle($this->decider(), $applicationId, ApplicationStatus::UNDER_REVIEW, 'Keep the note for the record.');

        // Second decision WITHOUT a note (a note-less later decision).
        $decide->handle($this->decider(), $applicationId, ApplicationStatus::APPROVED, '');

        $row = db()->table('creator_applications')
            ->select('decision_note, updated_at')
            ->where('id', $applicationId)
            ->get()
            ->getRowArray();

        self::assertSame('Keep the note for the record.', $row['decision_note'], 'PM-AUD-05 §3.4: a note-less later decision preserves the stored note.');
        self::assertNotSame('2026-12-30 09:00:00', $row['updated_at'], 'PM-AUD-05 §3.4: the CAS write stamps updated_at.');
        self::assertNotSame('', (string) $row['updated_at']);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(
            self::OWNER,
            'boundary-owner@example.test',
            ['creator'],
            [],
            'req_creator_boundary',
        );
    }

    /** The decision lane's actor: an admin holding the decide permission. */
    private function decider(): ActorContext
    {
        return new ActorContext(
            909,
            'boundary-decider@example.test',
            ['admin'],
            [\Common\Authorization\Permissions::CREATOR_APPLICATIONS_DECIDE],
            'req_creator_boundary_decide',
        );
    }
}

final class ThrowingAuditWriter implements AuditWriterInterface
{
    public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
    {
        throw new RuntimeException('audit_logs insert failed (boundary lane)');
    }
}

final class AuditRecorder implements AuditWriterInterface
{
    /** @var list<string> */
    public array $actions = [];

    public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
    {
        $this->actions[] = $action;
    }
}
