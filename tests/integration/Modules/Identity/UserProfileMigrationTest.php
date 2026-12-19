<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Identity;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;
use Modules\Identity\Database\Migrations\CreateUserProfiles;
use Modules\Identity\Domain\Entities\UserProfile;
use Modules\Identity\Infrastructure\Models\UserProfileModel;
use Modules\Identity\Infrastructure\UserProfileRepository;
use Tests\Support\TestCase;

/**
 * user_profiles migration + model round-trip on the SQLite in-memory test
 * connection (Config\Database::$tests). Shield's own migrations create the
 * real `users` table at the owner environment (`php spark migrate --all`);
 * for this self-contained test a minimal users stub is forged first so the
 * FK target exists.
 *
 * @covers PRD AUTH-001 (profile storage) and §10.1 (user_profiles schema)
 */
final class UserProfileMigrationTest extends TestCase
{
    private Forge $forge;
    private BaseConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conn = \Config\Database::connect();
        $this->forge = \Config\Database::forge();

        // Minimal users stub: no-op while Shield's real users table (from the
        // once-migration) is present — createTable IF NOT EXISTS.
        $this->forge->addField([
            'id'    => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'email' => ['type' => 'VARCHAR', 'constraint' => 254, 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('users', true);

        // Guarded: the once-migration already ran this migration for the
        // first test of the shared persistent schema.
        if (! \Tests\Support\Table::exists('user_profiles')) {
            (new CreateUserProfiles())->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table). The users table is Shield's REAL
        // table from the once-migration and must survive: dropping it here
        // starved every later lane of db_users.
        if (\Tests\Support\Table::exists('user_profiles')) {
            \Tests\Support\Table::clear('user_profiles');
        }

        parent::tearDown();
    }

    public function testMigrationCreatesTableWithExpectedColumns(): void
    {
        $this->assertTrue(\Tests\Support\Table::exists('user_profiles'));

        $columns = $this->conn->getFieldNames('user_profiles');

        $this->assertContains('id', $columns, 'user_profiles.id');
        $this->assertContains('user_id', $columns, 'user_profiles.user_id');
        $this->assertContains('display_name', $columns, 'user_profiles.display_name');
        $this->assertContains('created_at', $columns, 'user_profiles.created_at');
        $this->assertContains('updated_at', $columns, 'user_profiles.updated_at');
    }

    public function testModelInsertAndEntityReadRoundTrip(): void
    {
        $this->insertRow('users', ['id' => 1, 'email' => 'one@example.test']);

        $model = new UserProfileModel();

        $insertId = $model->insert(['user_id' => 1, 'display_name' => 'Shown Name'], true);

        $this->assertIsInt($insertId);
        $this->assertGreaterThan(0, $insertId);

        /** @var UserProfile $profile */
        $profile = $model->find($insertId);

        $this->assertInstanceOf(UserProfile::class, $profile);
        $this->assertSame(1, $profile->userId);
        $this->assertSame('Shown Name', $profile->displayName);

        // Model timestamps are active ($useTimestamps).
        $this->assertNotNull($profile->createdAt);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string) $profile->createdAt,
        );
    }

    public function testRepositoryUsesExplicitProjectionAndHydratesEntity(): void
    {
        $this->insertRow('users', ['id' => 2, 'email' => 'two@example.test']);

        $model      = new UserProfileModel();
        $repository = new UserProfileRepository($model);

        $model->insert(['user_id' => 2, 'display_name' => null]);

        $profile = $repository->findByUserId(2);

        $this->assertNotNull($profile);
        $this->assertSame(2, $profile->userId);
        $this->assertNull($profile->displayName);

        $this->assertNull($repository->findByUserId(999));
    }

    public function testUserIdIsUnique(): void
    {
        $this->insertRow('users', ['id' => 3, 'email' => 'three@example.test']);

        $model = new UserProfileModel();

        $model->insert(['user_id' => 3, 'display_name' => null]);

        // Second row for the same user must trip the UNIQUE(user_id) key.
        $this->expectException(\CodeIgniter\Database\Exceptions\DatabaseException::class);
        $model->insert(['user_id' => 3, 'display_name' => 'dupe']);
    }

    /**
     * Test scaffolding helper: raw row insert on the shared test connection
     * (the DBPrefix from Config\Database::$tests is applied by the driver).
     */
    private function insertRow(string $table, array $row): void
    {
        $this->conn->table($table)->insert($row);
    }
}
