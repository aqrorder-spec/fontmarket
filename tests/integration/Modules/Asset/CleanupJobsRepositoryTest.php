<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Asset\Database\Migrations\CreateAssetCleanupJobs;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Asset\Domain\Entities\AssetCleanupJob;
use Modules\Asset\Domain\Enums\CleanupJobStatus;
use Modules\Asset\Infrastructure\Models\AssetCleanupJobsModel;
use Modules\Asset\Infrastructure\Repositories\DatabaseAssetCleanupJobRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * S3-M09 persistence lane: the asset_cleanup_jobs migration over the
 * SQLite tests lane — the round-trip (created_at stamped), the
 * (job_kind, object_key) unique rejecting duplicates, the due-batch
 * selection (future next_attempt_at excluded, done/dead never
 * re-selected), the state-transition save, the READY-version selection
 * (the reconciliation lane's input), and the stats aggregation.
 * Staging mirrors the production migration order (users -> assets ->
 * versions -> the cleanup ledger).
 *
 * @covers S3-M09
 */
final class CleanupJobsRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabaseAssetCleanupJobRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryTestDatabase::ensureUsersTable();
        DeliveryTestDatabase::user(7);

        if (! Table::exists('asset_versions')) {
            (new CreateAssetTables())->up();
        }

        if (! Table::exists('asset_cleanup_jobs')) {
            (new CreateAssetCleanupJobs())->up();
        }

        $this->repository = new DatabaseAssetCleanupJobRepository(
            new AssetCleanupJobsModel(),
            new FixedClock(),
        );
    }

    protected function tearDown(): void
    {
        Table::clear('asset_cleanup_jobs');
        Table::clear('asset_versions');
        Table::clear('assets');

        parent::tearDown();
    }

    public function testTheMigrationRoundTripsALedgerRow(): void
    {
        $enqueued = $this->repository->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijAB.woff2', 'boom');

        self::assertNotNull($enqueued->id);
        self::assertNotNull($enqueued->createdAt, 'The repository stamps created_at.');
        self::assertSame(CleanupJobStatus::PENDING, $enqueued->status);
        self::assertSame(0, $enqueued->attempts, 'A fresh row carries zero attempts.');

        $found = $this->repository->findFor('object-delete', 'derived/0123456789abcdefghijAB.woff2');

        self::assertNotNull($found, 'The row re-reads through the (kind, key).');
        self::assertSame($enqueued->id, $found->id);
        self::assertSame('boom', $found->lastError);
    }

    public function testTheUniqueKeyRejectsDuplicates(): void
    {
        $first  = $this->repository->enqueueIfAbsent('object-delete', 'staging/0123456789abcdefghijCD.bin', 'boom');
        $second = $this->repository->enqueueIfAbsent('object-delete', 'staging/0123456789abcdefghijCD.bin', 'boom again');

        self::assertSame($first->id, $second->id, 'The same (kind, key) returns the EXISTING row — never a duplicate.');
        self::assertCount(1, db()->table('asset_cleanup_jobs')->get()->getResultArray());

        // The DB constraint itself (the enqueue-race backstop): a RAW
        // second insert for the same (kind, key) must violate the unique.
        db()->table('asset_cleanup_jobs')->insert([
            'job_kind'        => 'object-delete',
            'object_key'      => 'staging/0123456789abcdefghijQR.bin',
            'status'          => CleanupJobStatus::PENDING->value,
            'attempts'        => 0,
            'last_error'      => 'race',
            'next_attempt_at' => '2026-12-18 10:00:00',
            'created_at'      => '2026-12-18 10:00:00',
            'updated_at'      => '2026-12-18 10:00:00',
        ]);

        try {
            db()->table('asset_cleanup_jobs')->insert([
                'job_kind'        => 'object-delete',
                'object_key'      => 'staging/0123456789abcdefghijQR.bin',
                'status'          => CleanupJobStatus::PENDING->value,
                'attempts'        => 0,
                'last_error'      => 'race loser',
                'next_attempt_at' => '2026-12-18 10:00:00',
                'created_at'      => '2026-12-18 10:00:00',
                'updated_at'      => '2026-12-18 10:00:00',
            ]);
            self::fail('A second raw row for the same (kind, key) must violate the unique key.');
        } catch (\Throwable $duplicate) {
            self::assertMatchesRegularExpression(
                '/constraint|duplicate|unique/i',
                (string) $duplicate->getMessage(),
                'Expected the unique-constraint violation, got: ' . $duplicate->getMessage(),
            );
        }
    }

    public function testTheDueBatchSelection(): void
    {
        $due    = $this->repository->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijEF.woff2', 'boom');
        $future = $this->repository->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijGH.woff2', 'boom');

        db()->table('asset_cleanup_jobs')->where('id', $future->id)->update(['next_attempt_at' => '2099-01-01 00:00:00']);

        $ids = array_map(static fn (AssetCleanupJob $job): ?int => $job->id, $this->repository->findDueBatch(10));

        self::assertContains($due->id, $ids, 'A due row is selected.');
        self::assertNotContains($future->id, $ids, 'A future backoff window is excluded.');

        $closed = $this->repository->save($due->asDone('2026-12-18 10:00:05'));

        self::assertSame(CleanupJobStatus::DONE, $closed->status, 'The state transition persists.');

        $idsAfter = array_map(static fn (AssetCleanupJob $job): ?int => $job->id, $this->repository->findDueBatch(10));

        self::assertNotContains($closed->id, $idsAfter, 'A done row is never re-selected.');
    }

    public function testTheStatsAggregation(): void
    {
        $this->repository->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijIJ.woff2', 'boom');
        $this->repository->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijKL.woff2', 'boom');

        $terminal = $this->repository->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijMN.woff2', 'boom');
        $this->repository->save($terminal->asDead(5, 'terminal failure', '2026-12-18 11:00:00'));

        $stats = $this->repository->countByStatus();

        self::assertSame(2, $stats['pending'] ?? 0, 'Two rows stay pending.');
        self::assertSame(1, $stats['dead'] ?? 0, 'The terminal state is aggregated.');
        self::assertSame(0, $stats['done'] ?? 0);
    }

    public function testTheReadyVersionSelection(): void
    {
        $ready    = $this->versionRow('ready');
        $notReady = $this->versionRow('validated');

        $ids = $this->repository->findReadyVersionIds(10);

        self::assertContains($ready, $ids, 'A READY version is selected (the reconciliation input).');
        self::assertNotContains($notReady, $ids, 'A non-ready version is never selected.');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    /** Stage an asset_version row through the FK chain; returns the version id. */
    private function versionRow(string $status): int
    {
        $db = db();

        $db->table('assets')->insert([
            'user_id'     => 7,
            'asset_class' => 'private-master',
            'kind'        => 'font-file',
            'created_at'  => '2026-12-27 10:00:00',
            'updated_at'  => '2026-12-27 10:00:00',
        ]);

        $assetId = (int) $db->insertID();

        $db->table('asset_versions')->insert([
            'asset_id'     => $assetId,
            'version_no'   => 1,
            'object_key'   => sprintf('private-master/m%021d.woff2', $assetId % 10 ** 21),
            'status'       => $status,
            'content_type' => 'font/otf',
            'uploaded_by'  => 7,
            'created_at'   => '2026-12-27 10:00:00',
            'updated_at'  => '2026-12-27 10:00:00',
        ]);

        return (int) $db->insertID();
    }
}
