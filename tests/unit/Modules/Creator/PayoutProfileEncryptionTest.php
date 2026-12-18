<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Creator;

use CodeIgniter\Encryption\Encryption;
use CodeIgniter\Encryption\Exceptions\EncryptionException;
use CodeIgniter\Encryption\EncrypterInterface;
use Modules\Creator\Domain\Entities\CreatorPayoutProfile;
use Modules\Creator\Infrastructure\Repositories\CreatorPayoutProfileRepository;
use Tests\Support\TestCase;

/**
 * CRT-005: payout sensitive fields are ENCRYPTED AT REST.
 *
 * Lives in the unit lane (REA-MAP §4.2 maps CRT-005 to unit) but stages a
 * tiny SQLite table directly via Forge because "encrypted at rest" can
 * only be proven against a persisted column. The repository is the only
 * encryption seam (service('encrypter') inside the repository ONLY).
 *
 * @covers CRT-005
 */
final class PayoutProfileEncryptionTest extends TestCase
{
    private const TABLE = 'creator_payout_profiles';

    private const HOLDER  = 'Jane Doe';
    private const NUMBER = '000123456789';
    private const ROUTING = '000-00-9';

    private CreatorPayoutProfileRepository $repository;

    private EncrypterInterface $encrypter;

    protected function setUp(): void
    {
        parent::setUp();

        // Test-only key material (env keys are for runtime; nothing hardcoded
        // in module code — CRT-005 key-from-env rule).
        $config        = new \Config\Encryption();
        $config->key   = bin2hex(random_bytes(32));
        $this->encrypter = (new Encryption($config))->initialize($config);

        $this->createTable();

        $this->repository = new CreatorPayoutProfileRepository($this->encrypter);
    }

    protected function tearDown(): void
    {
        \Config\Database::forge()->dropTable(self::TABLE, true);

        parent::tearDown();
    }

    public function testSensitiveColumnsNeverStorePlaintext(): void
    {
        $this->saveProfile();

        $row = db()->table(self::TABLE)
            ->select('account_holder_enc, account_number_enc, routing_code_enc')
            ->where('user_id', 7)
            ->get()
            ->getRowArray();

        self::assertNotNull($row);
        self::assertNotSame(self::HOLDER, $row['account_holder_enc']);
        self::assertNotSame(self::NUMBER, $row['account_number_enc']);
        self::assertNotSame(self::ROUTING, $row['routing_code_enc']);
        self::assertStringNotContainsString(self::HOLDER, (string) $row['account_holder_enc']);
        self::assertStringNotContainsString(self::NUMBER, (string) $row['account_number_enc']);
        self::assertNotFalse(base64_decode((string) $row['account_holder_enc'], true), 'Ciphertext is base64-wrapped.');
    }

    public function testRoundTripDecryptsToOriginalValues(): void
    {
        $stored = $this->saveProfile();

        self::assertSame(self::HOLDER, $stored->accountHolder);
        self::assertSame(self::NUMBER, $stored->accountNumber);
        self::assertSame(self::ROUTING, $stored->routingCode);

        $reloaded = $this->repository->findByUserId(7);

        self::assertNotNull($reloaded);
        self::assertSame(self::HOLDER, $reloaded->accountHolder);
        self::assertSame(self::NUMBER, $reloaded->accountNumber);
        self::assertSame(self::ROUTING, $reloaded->routingCode);
        self::assertNotNull($reloaded->id);
    }

    public function testEachSaveReEncryptsWithAFreshIv(): void
    {
        $this->saveProfile();
        $first = $this->storedCiphertext('account_holder_enc');

        $this->saveProfile(); // same plaintext, second save
        $second = $this->storedCiphertext('account_holder_enc');

        self::assertNotSame($first, $second, 'Random IV must produce different ciphertext for identical plaintext.');
    }

    public function testWrongKeyCannotDecrypt(): void
    {
        $this->saveProfile();

        $config      = new \Config\Encryption();
        $config->key = bin2hex(random_bytes(32)); // different key material
        $otherKey    = (new Encryption($config))->initialize($config);

        $this->expectException(EncryptionException::class);
        (new CreatorPayoutProfileRepository($otherKey))->findByUserId(7);
    }

    public function testUpdateOverwritesCiphertextInPlace(): void
    {
        $this->saveProfile();

        $this->repository->save(new CreatorPayoutProfile(
            id: null,
            userId: 7,
            payoutMethod: 'bank',
            accountHolder: 'John Public',
            accountNumber: '987654321',
            routingCode: null,
            createdAt: null,
            updatedAt: null,
        ));

        $rows = db()->table(self::TABLE)
            ->select('id, user_id')
            ->where('user_id', 7)
            ->get()
            ->getResultArray();

        self::assertCount(1, $rows, 'One payout profile per user (upsert, no duplicates).');

        $reloaded = $this->repository->findByUserId(7);
        self::assertSame('John Public', $reloaded->accountHolder);
    }

    public function testExistsForUserSkipsDecryption(): void
    {
        self::assertFalse($this->repository->existsForUser(7));

        $this->saveProfile();

        self::assertTrue($this->repository->existsForUser(7));
    }

    private function saveProfile(): CreatorPayoutProfile
    {
        return $this->repository->save(new CreatorPayoutProfile(
            id: null,
            userId: 7,
            payoutMethod: 'bank',
            accountHolder: self::HOLDER,
            accountNumber: self::NUMBER,
            routingCode: self::ROUTING,
            createdAt: null,
            updatedAt: null,
        ));
    }

    private function storedCiphertext(string $column): string
    {
        $row = db()->table(self::TABLE)
            ->select($column)
            ->where('user_id', 7)
            ->get()
            ->getRowArray();

        return (string) $row[$column];
    }

    /**
     * Mirror of the payout columns from the module migration (SQLite).
     */
    private function createTable(): void
    {
        $forge = \Config\Database::forge();

        $forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'user_id' => [
                'type'     => 'BIGINT',
                'constraint' => 20,
                'unsigned' => true,
            ],
            'payout_method' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'account_holder_enc' => [
                'type' => 'TEXT',
            ],
            'account_number_enc' => [
                'type' => 'TEXT',
            ],
            'routing_code_enc' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $forge->addPrimaryKey('id');
        $forge->addUniqueKey('user_id');
        $forge->createTable(self::TABLE, true);
    }
}
