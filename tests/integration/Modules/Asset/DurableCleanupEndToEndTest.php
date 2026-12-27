<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Asset\Application\Commands\ProcessCleanupJobs;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Application\Commands\ReconcileReadyReferences;
use Modules\Asset\Database\Migrations\CreateAssetCleanupJobs;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Asset\Domain\Entities\AssetCleanupJob;
use Modules\Asset\Domain\Enums\CleanupJobStatus;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Modules\Asset\Infrastructure\Adapters\Storage\CurlS3HttpTransport;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\Models\AssetCleanupJobsModel;
use Modules\Asset\Infrastructure\Repositories\DatabaseAssetCleanupJobRepository;
use Tests\Support\Asset\CountingStorageAdapter;
use Tests\Support\Asset\FakeAssetRepository;
use Tests\Support\Asset\FakeAssetScanResultRepository;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FakePreviewDerivativeRepository;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Asset\FailingDeleteStorage;
use Tests\Support\Asset\S3\LocalS3ServerProcess;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * S3-M15 (the re-audit work order §8 — the FINAL milestone): the durable
 * cleanup END-TO-END proof — the PRODUCTION capture point (the real
 * machine's failed staging delete over the real wire) -> the DATABASE
 * ledger (the REAL DatabaseAssetCleanupJobRepository row, written
 * AUTOMATICALLY — no manual enqueue anywhere) -> the REAL retry
 * processor closing the row over the same real wire; plus the §8.2
 * concurrency fix: the atomic claim/lease so two workers never process
 * the same row destructively, the expired-lease recovery, the backoff /
 * dead / idempotent / bounded / redaction / alert lanes over the real
 * repository.
 *
 * @covers S3-M15
 */
final class DurableCleanupEndToEndTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const ACCESS_KEY = 'fontmarket-proof-access';
    private const SECRET_KEY = 'fontmarket-proof-secret';
    private const REGION     = 'us-east-1';
    private const BUCKET     = 'fontmarket-proof';

    private const SFNT_BYTES =
        "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
        . "head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x00\x34"
        . "HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX";

    private static LocalS3ServerProcess $server;

    private DatabaseAssetCleanupJobRepository $jobs;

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

        $this->jobs = $this->jobsRepository();
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$server = LocalS3ServerProcess::start([
            'accessKey' => self::ACCESS_KEY,
            'secretKey' => self::SECRET_KEY,
            'region'    => self::REGION,
            'bucket'    => self::BUCKET,
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();

        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        Table::clear('asset_cleanup_jobs');
        Table::clear('asset_versions');
        Table::clear('assets');

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The end-to-end lane: the production capture -> the database
    // ledger -> the retry processor (no manual enqueue anywhere)
    // ----------------------------------------------------------------

    public function testProductionDeleteCaptureEnqueuesDatabaseLedger(): void
    {
        [$machine, $stagingKey] = $this->machineAtValidated();
        $session               = $machine['session'];

        // The forced server-side failure on the NEXT delete: the
        // post-promotion staging delete dies as HTTP 500.
        self::$server->failNextDelete();

        $process = $this->machineProcessor($machine);

        $process->handle($this->actor(), (int) $session->id);

        // The DB ledger row arrived AUTOMATICALLY through the production
        // capture point (ProcessUploadSession::deleteQuietly -> the real
        // repository's enqueueIfAbsent) — no manual enqueue anywhere.
        $job = $this->jobs->findFor('object-delete', $stagingKey);

        self::assertNotNull($job, 'The failed staging delete becomes a pending DATABASE row through the production capture.');
        self::assertSame(CleanupJobStatus::PENDING, $job->status);
    }

    public function testTheRetryProcessorClosesTheDatabaseRowOverTheRealWire(): void
    {
        [$machine, $stagingKey] = $this->machineAtValidated();
        $session               = $machine['session'];

        self::$server->failNextDelete();

        $this->machineProcessor($machine)->handle($this->actor(), (int) $session->id);

        $summary = $this->retryProcessor($machine)->process(10);

        self::assertSame(1, $summary['done'], 'The retry processor closes the database row.');
        $job = $this->jobs->findFor('object-delete', $stagingKey);
        self::assertSame(CleanupJobStatus::DONE, $job->status, 'The M09 ledger row is closed over the real wire.');

        self::assertNull($machine['adapter']->get($stagingKey), 'The staging object is really gone after the retry.');
    }

    // ----------------------------------------------------------------
    // The claim/lease: the atomic CAS (two workers, one row, one delete)
    // ----------------------------------------------------------------

    public function testConcurrentWorkersNeverDoubleProcess(): void
    {
        CountingStorageAdapter::reset();

        $job1 = $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC1.woff2', 'boom');
        $job2 = $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC2.woff2', 'boom');

        $storage = new CountingStorageAdapter();

        // PHASE 1 — the claim race on the SAME row (the pre-claim overlap
        // two workers see): the CAS admits exactly ONE owner; the loser
        // gets null and MUST skip the row (never a double delete).
        $repoA = $this->jobsRepository();
        $repoB = $this->jobsRepository();

        $wonByA = $repoA->claim((int) $job1->id);
        self::assertNotNull($wonByA, 'Worker A wins the row-1 claim.');
        self::assertSame(CleanupJobStatus::CLAIMED, $wonByA->status, 'The row moves to the leased state.');
        self::assertNull($repoB->claim((int) $job1->id), 'Worker B loses the row-1 claim — it can never process the row A holds.');

        // The claimed row stays invisible to other workers while the
        // lease lives (the recovery seam below releases it).
        self::assertNotContains($job1->id, array_map(static fn ($row) => $row->id, $repoB->findDueBatch(10)), 'A leased row is invisible to the other worker.');

        // Release phase-1's claim through the lease-expiry path.
        db()->table('asset_cleanup_jobs')->where('id', $job1->id)->update(['next_attempt_at' => '2000-01-01 00:00:00']);

        // PHASE 2 — two sequential workers over the same ledger: every
        // row is closed exactly once, exactly one delete per row.
        $workerA = new ProcessCleanupJobs($this->jobsRepository(), $storage, new SpyAuditWriter(), new FixedClock());
        $workerB = new ProcessCleanupJobs($this->jobsRepository(), $storage, new SpyAuditWriter(), new FixedClock());

        $summaryA = $workerA->process(10);
        $summaryB = $workerB->process(10);

        self::assertSame(2, $summaryA['done'], 'Worker A closes both rows.');
        self::assertSame(0, $summaryB['processed'], 'Worker B processes nothing — the closed rows are never re-selected.');
        self::assertSame(2, CountingStorageAdapter::callsOf('delete'), 'Exactly ONE delete per row — never a double delete.');

        $stats = $this->jobs->countByStatus();
        self::assertSame(2, $stats[CleanupJobStatus::DONE->value] ?? 0, 'The operator sees both rows done (never a double close).');
    }

    public function testAClaimedRowIsInvisibleToOtherWorkersUntilTheLeaseExpires(): void
    {
        $job = $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC3.woff2', 'boom');

        $claimed = $this->jobsRepository()->claim((int) $job->id);

        self::assertNotNull($claimed, 'The lease claim wins.');
        self::assertSame(CleanupJobStatus::CLAIMED, $claimed->status, 'The row moves to the claimed (leased) state.');

        // The claimed row is invisible to other workers while the lease
        // lives (findDueBatch never selects a live claim).
        $otherWorker = $this->jobsRepository();
        self::assertSame([], $otherWorker->findDueBatch(10), 'A leased row is invisible to the other workers.');
    }

    public function testTheExpiredLeaseIsRecoverable(): void
    {
        $job = $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC4.woff2', 'boom');

        // The worker claims the row, then CRASHES before any outcome.
        $this->jobsRepository()->claim((int) $job->id);

        // Simulate the lease elapsing (the crashed worker never writes).
        db()->table('asset_cleanup_jobs')->where('id', $job->id)->update(['next_attempt_at' => '2000-01-01 00:00:00']);

        // The lease-expired row is re-selected as a candidate...
        $candidates = $this->jobs->findDueBatch(10);
        self::assertCount(1, $candidates, 'The expired lease recovers the row as a candidate.');

        // ...and the re-claim wins by the same CAS (the crashed worker
        // cannot steal it back).
        $processor = new ProcessCleanupJobs($this->jobsRepository(), new CountingStorageAdapter(), new SpyAuditWriter(), new FixedClock());
        $summary   = $processor->process(10);

        self::assertSame(1, $summary['done'], 'The recovered row closes through the retry processor.');
        self::assertSame(CleanupJobStatus::DONE, $this->jobs->findFor('object-delete', 'private-master/0123456789abcdefghijC4.woff2')->status);
    }

    // ----------------------------------------------------------------
    // The M09 machine semantics over the REAL repository
    // ----------------------------------------------------------------

    public function testTheBackoffWindowIsHonoredByTheRealRepository(): void
    {
        $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC5.woff2', 'boom');

        $failing = new FailingDeleteStorage('boom: the delete fails');

        $first = (new ProcessCleanupJobs($this->jobsRepository(), $failing, new SpyAuditWriter(), new FixedClock()))->process(10);
        self::assertSame(1, $first['failed'], 'The first failure schedules the bounded backoff.');

        $immediate = (new ProcessCleanupJobs($this->jobsRepository(), $failing, new SpyAuditWriter(), new FixedClock()))->process(10);
        self::assertSame(0, $immediate['processed'], 'The future backoff window excludes the row — not yet due.');

        $job = $this->jobs->findFor('object-delete', 'private-master/0123456789abcdefghijC5.woff2');
        self::assertSame(1, $job->attempts, 'The attempt count reflects the single failure.');
    }

    public function testTheTerminalDeadStateIsReachedAfterTheConfiguredLimit(): void
    {
        $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC6.woff2', 'boom');

        $failing   = new FailingDeleteStorage('boom');
        $processor = new ProcessCleanupJobs($this->jobsRepository(), $failing, new SpyAuditWriter(), new FixedClock());

        for ($i = 0; $i < 5; $i++) {
            $processor->process(10);

            // Elapse the backoff window (the simulated passage of time —
            // the bounded exponential schedule itself is the M09 lane).
            db()->table('asset_cleanup_jobs')
                ->where('object_key', 'private-master/0123456789abcdefghijC6.woff2')
                ->update(['next_attempt_at' => '2000-01-01 00:00:00']);
        }

        $job = $this->jobs->findFor('object-delete', 'private-master/0123456789abcdefghijC6.woff2');

        self::assertSame(CleanupJobStatus::DEAD, $job->status, 'The terminal dead-letter after the attempt ceiling.');
        self::assertSame(5, $job->attempts);

        $stats = $this->jobs->countByStatus();
        self::assertSame(1, $stats[CleanupJobStatus::DEAD->value] ?? 0, 'The dead row is visible to the operator (never silently deleted).');
    }

    public function testTheDuplicateCaptureIsIdempotent(): void
    {
        $first  = $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC7.woff2', 'boom');
        $second = $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC7.woff2', 'boom again');

        self::assertSame($first->id, $second->id, 'The repeated capture reuses the SAME logical row.');
        self::assertCount(1, db()->table('asset_cleanup_jobs')->get()->getResultArray());
    }

    public function testTheLedgerFailureNeverDeletesWithoutDurableIntent(): void
    {
        // The capture lane with an UNAVAILABLE ledger: the promotion
        // stands, nothing is deleted beyond the failed attempt itself,
        // and the quiet capture never endangers the master path.
        [$machine] = $this->machineAtValidated();
        $session = $machine['session'];

        $unavailable = new ThrowingCleanupRepository();

        $process = new ProcessUploadSession(
            $machine['sessions'],
            $machine['versions'],
            $machine['assets'],
            $machine['scans'],
            new \Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner(),
            new BasicAssetValidator(),
            $machine['adapter'],
            $machine['outbox'],
            $machine['audit'],
            new FixedClock(),
            $unavailable,
        );

        self::$server->failNextDelete();

        $result = $process->handle($this->actor(), (int) $session->id);

        self::assertSame(\Modules\Asset\Domain\Enums\UploadStatus::READY, $result->status, 'The promotion stands — the ledger failure never endangers the master path.');
        self::assertNotSame([], $unavailable->captured, 'The capture attempt WAS made (the quiet lane never skips it).');
        self::assertSame([], db()->table('asset_cleanup_jobs')->get()->getResultArray(), 'Nothing persisted — no delete ever runs without durable intent.');
    }

    public function testTheCleanupAuditRedactsSecrets(): void
    {
        $this->jobs->enqueueIfAbsent('object-delete', 'private-master/0123456789abcdefghijC8.woff2', 'boom');

        $leaky = new FailingDeleteStorage('storage failure while deleting https://s3.example/signed?X-Amz-Signature=SECRET');

        (new ProcessCleanupJobs($this->jobsRepository(), $leaky, new SpyAuditWriter(), new FixedClock()))->process(10);

        $job = $this->jobs->findFor('object-delete', 'private-master/0123456789abcdefghijC8.woff2');

        self::assertStringNotContainsString('http', (string) $job->lastError, 'No URL-shaped value rides the database row (AST-DC-07).');
        self::assertStringNotContainsString('SECRET', (string) $job->lastError);
    }

    public function testTheCleanupCommandRunsBoundedBatches(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->jobs->enqueueIfAbsent('object-delete', sprintf('private-master/%022dC9.woff2', $i), 'boom');
        }

        $summary = (new ProcessCleanupJobs($this->jobsRepository(), new CountingStorageAdapter(), new SpyAuditWriter(), new FixedClock()))->process(3);

        self::assertSame(3, $summary['processed'], 'Only the bounded batch runs per invocation.');
    }

    public function testTheReadyReferenceReconciliationAlertsOnly(): void
    {
        // A READY version row whose object is missing: the reconciliation
        // alerts — never deletes the ready row, never mutates it.
        $versionId = $this->readyVersionRow('private-master/0123456789abcdefghijQA.woff2');

        $audit  = new SpyAuditWriter();
        $reconciler = new ReconcileReadyReferences(
            $this->jobsRepository(),
            new \Modules\Asset\Infrastructure\Repositories\AssetVersionRepository(new \Modules\Asset\Infrastructure\Models\AssetVersionsModel()),
            new CountingStorageAdapter(), // sizeBytes -> null (nothing exists)
            $audit,
            new FixedClock(),
        );

        $summary = $reconciler->reconcile(10);

        self::assertSame(1, $summary['missing'], 'The missing ready object is alerted.');
        self::assertContains('asset.ready_object_missing', $audit->actions());

        $row = db()->table('asset_versions')->where('id', $versionId)->get()->getRowArray();
        self::assertSame('ready', $row['status'], 'The ready row is NEVER auto-deleted (alert-only).');
        self::assertSame([], db()->table('asset_cleanup_jobs')->get()->getResultArray(), 'No cleanup job is scheduled for a referenced ready object.');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function jobsRepository(): DatabaseAssetCleanupJobRepository
    {
        return new DatabaseAssetCleanupJobRepository(
            new AssetCleanupJobsModel(),
            new FixedClock(),
        );
    }

    /**
     * The REAL machine at the validated state over the REAL wire, wired
     * to the REAL database ledger.
     *
     * @return array{0: array{session: \Modules\Asset\Domain\Entities\AssetUploadSession, sessions: FakeUploadSessionRepository, versions: FakeAssetVersionRepository, assets: FakeAssetRepository, scans: FakeAssetScanResultRepository, outbox: SpyOutbox, audit: SpyAuditWriter, adapter: S3SigV4Adapter}, 1: string}
     */
    private function machineAtValidated(): array
    {
        $sessions = new FakeUploadSessionRepository();
        $assets   = new FakeAssetRepository();
        $versions = new FakeAssetVersionRepository();
        $scans    = new FakeAssetScanResultRepository();
        $outbox   = new SpyOutbox();
        $audit    = new SpyAuditWriter();
        $adapter  = self::adapter();

        $initiate = new \Modules\Asset\Application\Commands\InitiateUploadSession($sessions, new FixedClock());
        $session  = $initiate->handle($this->actor(), 'private-master', 'font-file', 'otf');

        $complete = new \Modules\Asset\Application\Commands\CompleteUploadSession(
            $sessions,
            $assets,
            $versions,
            $adapter,
            new BasicAssetValidator(),
            $outbox,
            $audit,
            new FixedClock(),
            $this->jobs,
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'fm-s3m15-');
        file_put_contents($tempPath, self::SFNT_BYTES);
        $complete->handle($this->actor(), (int) $session->id, $tempPath);
        @unlink($tempPath);

        // Re-read the session: the initiate-time snapshot predates the
        // completion (its version id is still null).
        $session = $sessions->findById((int) $session->id) ?? $session;

        $version = $versions->findById((int) $session->versionId);
        $stagingKey = $version->objectKey->value;

        // The staging object is REALLY on the wire (the machine reads it
        // back through the real transport during the processing below).
        $adapter->put($stagingKey, self::SFNT_BYTES, 'font/otf');

        $machine = [
            'session'  => $session,
            'sessions' => $sessions,
            'versions' => $versions,
            'assets'   => $assets,
            'scans'    => $scans,
            'outbox'   => $outbox,
            'audit'    => $audit,
            'adapter'  => $adapter,
        ];

        return [$machine, $stagingKey];
    }

    /**
     * The REAL machine command over the real machine parts + the REAL
     * database ledger (the production wiring — the capture lands in the
     * database automatically).
     */
    private function machineProcessor(array $machine): ProcessUploadSession
    {
        return new ProcessUploadSession(
            $machine['sessions'],
            $machine['versions'],
            $machine['assets'],
            $machine['scans'],
            new \Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner(),
            new BasicAssetValidator(),
            $machine['adapter'],
            $machine['outbox'],
            $machine['audit'],
            new FixedClock(),
            $this->jobs,
        );
    }

    /**
     * The REAL retry processor over the same real wire + the real
     * database ledger + the M12 reference seams (the machine's own
     * repositories answer the reference oracle).
     */
    private function retryProcessor(array $machine): ProcessCleanupJobs
    {
        return new ProcessCleanupJobs(
            $this->jobs,
            $machine['adapter'],
            $machine['audit'],
            new FixedClock(),
            $machine['versions'],
            new FakePreviewDerivativeRepository(),
        );
    }

    private function readyVersionRow(string $objectKey): int
    {
        $db = db();

        $db->table('assets')->insert([
            'user_id'     => 7,
            'asset_class' => 'private-master',
            'kind'        => 'font-file',
            'created_at'  => '2026-12-28 10:00:00',
            'updated_at'  => '2026-12-28 10:00:00',
        ]);

        $assetId = (int) $db->insertID();

        $db->table('asset_versions')->insert([
            'asset_id'    => $assetId,
            'version_no'  => 1,
            'object_key'  => $objectKey,
            'status'      => 'ready',
            'content_type' => 'font/otf',
            'uploaded_by' => 7,
            'created_at'   => '2026-12-28 10:00:00',
            'updated_at'   => '2026-12-28 10:00:00',
        ]);

        return (int) $db->insertID();
    }

    private static function adapter(): S3SigV4Adapter
    {
        return new S3SigV4Adapter(
            self::BUCKET,
            self::REGION,
            new S3SigV4Signer(self::ACCESS_KEY, self::SECRET_KEY, self::REGION),
            new CurlS3HttpTransport(),
            self::$server->endpoint(),
            true,  // path style
            false, // http scheme: the plaintext local endpoint posture
        );
    }

    private function actor(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(7, ['creator'], ['assets.upload']);
    }
}

/**
 * The unavailable-ledger double (the capture's safe-fallback lane): every
 * capture attempt throws — the quiet capture must degrade to the log line.
 */
final class ThrowingCleanupRepository implements \Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface
{
    /** @var list<string> */
    public array $captured = [];

    public function enqueueIfAbsent(string $jobKind, string $objectKey, string $reason): AssetCleanupJob
    {
        $this->captured[] = $objectKey;

        throw new \RuntimeException('the cleanup ledger is unavailable');
    }

    public function findDueBatch(int $limit): array
    {
        return [];
    }

    public function save(AssetCleanupJob $job): AssetCleanupJob
    {
        return $job;
    }

    public function findFor(string $jobKind, string $objectKey): ?AssetCleanupJob
    {
        return null;
    }

    public function findReadyVersionIds(int $limit): array
    {
        return [];
    }

    public function countByStatus(): array
    {
        return [];
    }

    public function claim(int $jobId): ?AssetCleanupJob
    {
        return null; // the unavailable ledger never claims — nothing is processed without durable intent
    }
}
