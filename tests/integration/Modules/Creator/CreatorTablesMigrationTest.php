<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Creator;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Creator\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * Creator module migration coverage (PLAN.md §3 step 2; PRD §10.1).
 *
 * Stages ONLY the Creator namespace migrations on the SQLite tests group
 * (DatabaseTestTrait `$namespace = 'Modules\Creator'`), plus a minimal
 * `users` stand-in table because the FKs reference Shield's users table
 * (owned by Identity/Shield migrations which are not part of this branch).
 *
 * @covers CRT-001 CRT-002 CRT-003 CRT-004 CRT-005
 */
final class CreatorTablesMigrationTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Creator';

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureUsersStandIn();
    }

    public function testAllFourCreatorTablesExist(): void
    {
        foreach (['creator_applications', 'creator_profiles', 'creator_stores', 'creator_payout_profiles'] as $table) {
            self::assertTrue(
                \Tests\Support\Table::exists($table),
                sprintf('Table %s must be created by the Creator migration.', $table),
            );
        }
    }

    public function testApplicationCarriesDecisionHistoryColumns(): void
    {
        $fields = db()->getFieldData('creator_applications');

        $names = array_map(static fn (object $field): string => $field->name, $fields);

        // CRT-001 acceptance: applicant, status, submitted_at, reviewer, decision history.
        foreach ([
            'id', 'user_id', 'status', 'submitted_at',
            'decided_by', 'decided_at', 'decision_note',
            'created_at', 'updated_at',
        ] as $column) {
            self::assertContains($column, $names, sprintf('creator_applications.%s must exist.', $column));
        }

        self::assertNotContains('deleted_at', $names, 'No soft deletes: decision history must stay (PRD §10.6).');
    }

    public function testStoreSlugUniqueIndexRejectsDuplicates(): void
    {
        $this->insertUser(7);

        $this->hasInDatabase('creator_stores', [
            'user_id'      => 7,
            'slug'         => 'taken-slug',
            'display_name' => 'Seven Fonts',
            'tagline'      => null,
            'bio'          => null,
            'created_at'   => '2026-12-18 01:00:00',
            'updated_at'   => '2026-12-18 01:00:00',
        ]);

        $this->insertUser(8);

        try {
            db()->table('creator_stores')->insert([
                'user_id'      => 8,
                'slug'         => 'taken-slug',
                'display_name' => 'Other Foundry',
                'created_at'   => '2026-12-18 01:00:00',
                'updated_at'   => '2026-12-18 01:00:00',
            ]);
            $violated = false;
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'Duplicate store slug must be rejected by the unique index (CRT-002).');
        self::assertSame(
            1,
            db()->table('creator_stores')->where('slug', 'taken-slug')->countAllResults(),
        );
    }

    public function testOneStorePerUser(): void
    {
        $this->insertUser(7);

        $this->hasInDatabase('creator_stores', [
            'user_id'      => 7,
            'slug'         => 'seven-fonts',
            'display_name' => 'Seven Fonts',
            'tagline'      => null,
            'bio'          => null,
            'created_at'   => '2026-12-18 01:00:00',
            'updated_at'   => '2026-12-18 01:00:00',
        ]);

        try {
            db()->table('creator_stores')->insert([
                'user_id'      => 7,
                'slug'         => 'seven-fonts-2',
                'display_name' => 'Second store attempt',
                'created_at'   => '2026-12-18 01:00:00',
                'updated_at'   => '2026-12-18 01:00:00',
            ]);
            $violated = false;
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'A user owns exactly one store (REA-MAP §2 actor note).');
    }

    public function testApplicationUserFkIsEnforced(): void
    {
        try {
            db()->table('creator_applications')->insert([
                // PM-RIDER-03 (2027-01-02): the INT UNSIGNED maximum as the
                // "no such user" probe — the shared schema's users
                // autoincrement reached 999 under this batch's new lanes
                // (the latent ordering hazard of the shared-db design).
                'user_id'      => 4294967295,
                'display_name' => 'Ghost Foundry',
                'status'       => 'submitted',
                'submitted_at' => '2026-12-18 01:00:00',
                'created_at'   => '2026-12-18 01:00:00',
                'updated_at'   => '2026-12-18 01:00:00',
            ]);
            $violated = false;
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'FK application.user_id -> users.id must be enforced.');
    }

    public function testPayoutProfileIsUniquePerUser(): void
    {
        $this->insertUser(7);

        $this->hasInDatabase('creator_payout_profiles', [
            'user_id'            => 7,
            'payout_method'      => 'bank',
            'account_holder_enc' => base64_encode('cipher-1'),
            'account_number_enc' => base64_encode('cipher-2'),
            'routing_code_enc'   => null,
            'created_at'         => '2026-12-18 01:00:00',
            'updated_at'         => '2026-12-18 01:00:00',
        ]);

        try {
            db()->table('creator_payout_profiles')->insert([
                'user_id'            => 7,
                'payout_method'      => 'bank',
                'account_holder_enc' => base64_encode('cipher-3'),
                'account_number_enc' => base64_encode('cipher-4'),
                'created_at'         => '2026-12-18 01:00:00',
                'updated_at'         => '2026-12-18 01:00:00',
            ]);
            $violated = false;
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'Exactly one payout profile per user (CRT-005).');
    }

    public function testDatabaseProviderMigrateCreatesCreatorTables(): void
    {
        // Sanity: the provider drives the same migration set as the trait.
        DatabaseProvider::migrate();

        self::assertTrue(\Tests\Support\Table::exists('creator_applications'));
        self::assertTrue(\Tests\Support\Table::exists('creator_profiles'));
        self::assertTrue(\Tests\Support\Table::exists('creator_stores'));
        self::assertTrue(\Tests\Support\Table::exists('creator_payout_profiles'));

        // NOTE: the regress() half of this check was removed — the runner-level
        // regress is BATCH-GLOBAL (MigrationRunner::regress() nulls its own
        // namespace), so exercising it mid-suite wipes the shared schema for
        // every later test (2026-12-19 CI audit). Row cleanup is exercised
        // through Tests\Support\Table::truncateMaster() instead.
    }

    /**
     * Minimal users stand-in (Shield owns the real users migrations).
     */
    private function ensureUsersStandIn(): void
    {
        if (\Tests\Support\Table::exists('users')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'email' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('users', true);
    }

    private function insertUser(int $id): void
    {
        // The Shield users table is NEVER row-cleared between tests, so a
        // re-insert of the same explicit id would hit the primary key.
        if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() !== null) {
            return;
        }

        db()->table('users')->insert([
            'id'    => $id,
            'email' => sprintf('user-%d@example.test', $id),
        ]);
    }
}
