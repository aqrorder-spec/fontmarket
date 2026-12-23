<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use Tests\Support\TestCase;

/**
 * ADR-0028 missing foreign-key anchors (audit DB-FK-001/002 @ a9d1743c)
 * on the SQLite tests lane: an upload session can no longer point at a
 * version row that does not exist, and a creator application decision
 * can no longer reference a missing user.
 *
 * @group Database
 *
 * @covers STR-007 CRT-001 (ADR-0028 DB-FK-001/002)
 */
final class MissingForeignKeysTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! \Tests\Support\Table::exists('users')) {
            $forge = \Config\Database::forge();
            $forge->addField([
                'id'    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'email' => ['type' => 'VARCHAR', 'constraint' => 255],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('users', true);
        }

        if (db()->table('users')->select('id')->where('id', 501)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert(['id' => 501, 'email' => 'fk-user-501@example.test']);
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testUploadSessionCannotPointAtAMissingAssetVersion(): void
    {
        db()->table('assets')->insert([
            'user_id'   => 501,
            'asset_class' => 'private',
            'kind'       => 'font-file',
            'created_at' => '2026-12-23 12:00:00',
            'updated_at' => '2026-12-23 12:00:00',
        ]);
        $assetId = (int) db()->insertID();

        $sessionRow = [
            'staging_key'        => 'fkst-' . substr(sha1('fk-session'), 0, 22),
            'user_id'            => 501,
            'asset_id'           => $assetId,
            'status'             => 'initiated',
            'asset_class'        => 'private',
            'kind'              => 'font-file',
            'original_filename'  => 'fk-test.otf',
            'created_at'         => '2026-12-23 12:05:00',
            'updated_at'         => '2026-12-23 12:05:00',
        ];

        try {
            db()->table('asset_upload_sessions')->insert($sessionRow + ['asset_version_id' => 999999]);
            self::fail('An upload session must not reference a missing asset_versions row (DB-FK-001).');
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            // Expected: the FK rejects the orphan pointer.
        }

        // The nullable pointer still works when NULL (pre-'uploaded'
        // sessions) and when it references a REAL version row.
        db()->table('asset_upload_sessions')->insert($sessionRow);
        self::assertGreaterThan(0, (int) db()->insertID());
    }

    public function testApplicationDecisionCannotReferenceAMissingUser(): void
    {
        $applicationRow = [
            'user_id'      => 501,
            'display_name' => 'FK Anchor Applicant',
            'portfolio_url' => 'https://example.test/portfolio',
            'status'       => 'approved',
            'submitted_at' => '2026-12-23 12:10:00',
            'created_at'   => '2026-12-23 12:10:00',
            'updated_at'   => '2026-12-23 12:10:00',
        ];

        try {
            db()->table('creator_applications')->insert($applicationRow + [
                'decided_by' => 999999,
                'decided_at' => '2026-12-23 12:15:00',
            ]);
            self::fail('A decision must not reference a missing users row (DB-FK-002).');
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            // Expected: the FK rejects the orphan decider.
        }

        db()->table('creator_applications')->insert($applicationRow + [
            'decided_by' => 501,
            'decided_at' => '2026-12-23 12:15:00',
        ]);
        self::assertGreaterThan(0, (int) db()->insertID());
    }
}
