<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\Repositories\AssetUploadSessionRepository;
use Modules\Asset\Infrastructure\Models\AssetUploadSessionsModel;
use Modules\Asset\Infrastructure\Services\NullEntitlementQuery;
use Tests\Support\Asset\FakeAssetRepository;
use Tests\Support\Asset\FakeAssetScanResultRepository;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

use function assert;
use function in_array;

/**
 * AST-DC-02 / AST-DC-08 lanes (Asset–S3 Distributed Consistency audit,
 * Batch A): the upload machine's stage writes are atomic + compare-and-set
 * fenced, and the completion path enforces the session TTL.
 *
 *   - expired session  -> typed refusal, row untouched (purge material);
 *   - concurrent worker advance (session or version row) -> typed
 *     UploadTransitionConflict, zero scan/promote/audit side effects;
 *   - purged-vanished session mid-completion -> typed refusal, no
 *     version row survives the transaction (fakes for the command-level
 *     contract + the REAL repository/DB lane for the rollback proof).
 *
 * @covers STR-006
 */
final class UploadMachineConsistencyTest extends TestCase
{
    private const SFNT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private FakeUploadSessionRepository $sessions;

    private FakeAssetRepository $assets;

    private FakeAssetVersionRepository $versions;

    private FakeAssetScanResultRepository $scans;

    private LocalFilesystemAdapter $storage;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = sys_get_temp_dir() . '/fm-machine-consistency-' . bin2hex(random_bytes(4));
        $this->sessions = new FakeUploadSessionRepository();
        $this->assets   = new FakeAssetRepository();
        $this->versions = new FakeAssetVersionRepository();
        $this->scans    = new FakeAssetScanResultRepository();
        $this->storage  = new LocalFilesystemAdapter($this->baseDir);
        $this->outbox   = new SpyOutbox();
        $this->audit    = new SpyAuditWriter();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // AST-DC-08: expired sessions are refused, never mutated
    // ----------------------------------------------------------------

    public function testExpiredSessionCompletionIsRefusedWithoutRowMutation(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        $sessionId = $this->initiate($actor, new FixedClock('2026-12-18 10:00:00'), ttlSeconds: 3600);
        $session = $this->sessions->findById($sessionId);
        assert($session !== null);

        $before = clone $session;

        // One hour + one second later: the TTL window is closed.
        $complete = $this->completeCommand(new FixedClock('2026-12-18 11:00:01'));

        try {
            $complete->handle($actor, $sessionId, $this->tempFile(self::SFNT_BYTES));
            self::fail('An expired session must be refused, not completed.');
        } catch (\Modules\Asset\Domain\Exceptions\InvalidUploadState $state) {
            self::assertStringContainsString('expired at "2026-12-18 11:00:00"', $state->getMessage());
        }

        $after = $this->sessions->findById($sessionId);

        self::assertNotNull($after, 'The expired row stays as purge material.');
        self::assertSame($before->status->value, $after->status->value, 'A refusal never mutates the row.');
        self::assertSame([], $this->versions->rows, 'No version row is created for an expired session.');
        self::assertSame([], $this->outbox->events, 'No outbox effect.');
        self::assertSame([], $this->audit->records, 'No audit effect.');
        self::assertFalse($this->storage->exists($session->stagingKey->value), 'No bytes staged.');
    }

    // ----------------------------------------------------------------
    // AST-DC-02: concurrent advance of the session row
    // ----------------------------------------------------------------

    public function testConcurrentSessionAdvanceSurfacesTypedConflictWithZeroSideEffects(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        [$sessionId, $versionId] = $this->stageUploadedSession($actor);

        // A gateway that lets a concurrent worker advance the STORED session
        // row to quarantined right after our read — our in-memory view is
        // stale by the time the CAS runs.
        $poisoned = new ConcurrentAdvancingSessions($this->sessions, $sessionId);

        $process = new ProcessUploadSession(
            $poisoned,
            $this->versions,
            $this->assets,
            $this->scans,
            new NoopAssetScanner(),
            new BasicAssetValidator(),
            $this->storage,
            $this->outbox,
            $this->audit,
            new FixedClock('2026-12-18 10:00:00'),
        );

        try {
            $process->handle($actor, $sessionId);
            self::fail('A concurrent session advance must surface the typed conflict.');
        } catch (\Modules\Asset\Domain\Exceptions\UploadTransitionConflict $conflict) {
            self::assertStringContainsString('advanced concurrently', $conflict->getMessage());
            self::assertStringContainsString('expected "uploaded", found "quarantined"', $conflict->getMessage());
        }

        // Zero machine effects from the LOSING worker: the only outbox/
        // audit entries are the staging completion's own (one upload event,
        // one upload audit) — no scan, no promote, no second anything.
        self::assertSame([], $this->scans->records, 'The losing worker never inserts a scan row.');
        self::assertCount(1, $this->outbox->events, 'Only the staged completion event remains.');
        self::assertCount(1, $this->audit->records, 'Only the staged completion audit remains.');

        $version = $this->versions->findById($versionId);

        self::assertNotNull($version);
        self::assertSame(UploadStatus::UPLOADED->value, $version->status->value, 'The version row never moved for the stale worker.');

        // The WINNER's advance survives: the stored session row is
        // quarantined (the concurrent worker's write), never double-written.
        $stored = $this->sessions->findById($sessionId);

        self::assertNotNull($stored);
        self::assertSame(UploadStatus::QUARANTINED->value, $stored->status->value);
    }

    public function testConcurrentVersionAdvanceSurfacesTypedConflict(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        [$sessionId, $versionId] = $this->stageUploadedSession($actor);

        // Same race, mirrored on the version row: a concurrent worker
        // advanced the VERSION to quarantined after our read.
        $sessionRepo = new ConcurrentAdvancingVersions($this->sessions, $this->versions, $versionId);

        $process = new ProcessUploadSession(
            $sessionRepo,
            new StaleVersionReader($this->versions, $versionId),
            $this->assets,
            $this->scans,
            new NoopAssetScanner(),
            new BasicAssetValidator(),
            $this->storage,
            $this->outbox,
            $this->audit,
            new FixedClock('2026-12-18 10:00:00'),
        );

        try {
            $process->handle($actor, $sessionId);
            self::fail('A concurrent version advance must surface the typed conflict.');
        } catch (\Modules\Asset\Domain\Exceptions\UploadTransitionConflict $conflict) {
            self::assertStringContainsString('Asset version', $conflict->getMessage());
            self::assertStringContainsString('advanced concurrently', $conflict->getMessage());
        }

        self::assertSame([], $this->scans->records);
        self::assertCount(1, $this->outbox->events, 'Only the staged completion event remains.');
        self::assertCount(1, $this->audit->records, 'Only the staged completion audit remains.');
    }

    // ----------------------------------------------------------------
    // AST-DC-08: purged-vanished session on the completion path
    // ----------------------------------------------------------------

    public function testCompletionAgainstAVanishedSessionRefusesLoudly(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        $sessionId = $this->initiate($actor, new FixedClock('2026-12-18 10:00:00'));

        // The purge deletes the row right after our owner-scoped read.
        $vanished = new VanishingSessions($this->sessions, $sessionId);

        $complete = new CompleteUploadSession(
            $vanished,
            $this->assets,
            $this->versions,
            $this->storage,
            new BasicAssetValidator(),
            $this->outbox,
            $this->audit,
            new FixedClock('2026-12-18 10:00:30'),
        );

        try {
            $complete->handle($actor, $sessionId, $this->tempFile(self::SFNT_BYTES));
            self::fail('A vanished session must refuse the completion loudly.');
        } catch (\Modules\Asset\Domain\Exceptions\UploadTransitionConflict $conflict) {
            self::assertStringContainsString('no longer exists', $conflict->getMessage());
        }

        self::assertSame([], $this->versions->rows, 'No version row was created.');
        self::assertSame([], $this->outbox->events);
        self::assertSame([], $this->audit->records);
    }

    // ----------------------------------------------------------------
    // AST-DC-08: mid-completion purge race — REAL repository + DB lane
    // ----------------------------------------------------------------

    public function testMidCompletionPurgeRaceLeavesNoCommittedVersionRowOnTheRealDatabase(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        // FK-honest staging: the session row anchors on a REAL users row.
        if (db()->table('users')->select('id')->where('id', 7)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert([
                'id'         => 7,
                'email'      => 'machine-consistency-7@example.test',
                'active'     => 1,
                'created_at' => '2026-12-18 09:00:00',
            ]);
        }

        $realSessions = new AssetUploadSessionRepository(new AssetUploadSessionsModel());
        $realVersions = new \Modules\Asset\Infrastructure\Repositories\AssetVersionRepository(
            new \Modules\Asset\Infrastructure\Models\AssetVersionsModel(),
        );
        $realAssets = new \Modules\Asset\Infrastructure\Repositories\AssetRepository(
            new \Modules\Asset\Infrastructure\Models\AssetsModel(),
        );

        // A session row on the REAL test database (initiated, 24h window).
        $initiated = new InitiateUploadSession($realSessions, new FixedClock('2026-12-18 10:00:00'));
        $session = $initiated->handle($actor, 'private-master', 'font-file', 'otf');

        // Gateway: let the initiated -> uploading CAS succeed, then purge
        // (DELETE) the row BEFORE the completion transaction's CAS runs.
        $purgedMidFlight = new PurgeAfterFirstWriteSessions($realSessions, (int) $session->id);

        $complete = new CompleteUploadSession(
            $purgedMidFlight,
            $realAssets,
            $realVersions,
            $this->storage,
            new BasicAssetValidator(),
            $this->outbox,
            $this->audit,
            new FixedClock('2026-12-18 10:00:30'),
        );

        try {
            $complete->handle($actor, (int) $session->id, $this->tempFile(self::SFNT_BYTES));
            self::fail('The purge race must refuse the completion loudly.');
        } catch (\Modules\Asset\Domain\Exceptions\UploadTransitionConflict $conflict) {
            self::assertStringContainsString('no longer exists', $conflict->getMessage());
        }

        // The REAL database rolled the transaction back: the version insert
        // is gone with the refused completion — the honest DB-level rollback
        // proof for the fake-vs-real distinction.
        $versionRows = db()->table('asset_versions')->where('uploaded_by', 7)->countAllResults();

        self::assertSame(0, $versionRows, 'The version insert rolled back with the refused completion.');
        self::assertNull($realSessions->findById((int) $session->id), 'The purged row stays purged.');

        // FK-honest: the draft asset row also rolled back with the refused
        // completion (no orphaned asset anchor).
        $assetRows = db()->table('assets')->where('user_id', 7)->countAllResults();

        self::assertSame(0, $assetRows, 'The draft asset insert rolled back too.');
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    private function initiate(\Common\Authorization\ActorContext $actor, FixedClock $clock, int $ttlSeconds = 86400): int
    {
        $session = (new InitiateUploadSession($this->sessions, $clock))->handle(
            $actor,
            finalClass: 'private-master',
            kind: 'font-file',
            extension: 'otf',
            sessionTtlSeconds: $ttlSeconds,
        );

        return (int) $session->id;
    }

    /**
     * Stage a session + version pair already at `uploaded` (the machine's
     * starting point for the process tail).
     *
     * @return array{0: int, 1: int}
     */
    private function stageUploadedSession(\Common\Authorization\ActorContext $actor): array
    {
        $sessionId = $this->initiate($actor, new FixedClock('2026-12-18 10:00:00'));

        $complete = $this->completeCommand(new FixedClock('2026-12-18 10:00:30'));
        $session = $complete->handle($actor, $sessionId, $this->tempFile(self::SFNT_BYTES));

        return [(int) $session->id, (int) $session->versionId];
    }

    private function completeCommand(FixedClock $clock): CompleteUploadSession
    {
        return new CompleteUploadSession(
            $this->sessions,
            $this->assets,
            $this->versions,
            $this->storage,
            new BasicAssetValidator(),
            $this->outbox,
            $this->audit,
            $clock,
        );
    }

    private function tempFile(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fm-upload-');
        file_put_contents((string) $path, $bytes);

        return (string) $path;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($dir);
    }
}

/**
 * Scripted gateway: the STORED session row advances right after our
 * owner-scoped read — the command's in-memory view is stale when the CAS
 * runs (AST-DC-02 session-row race).
 */
final class ConcurrentAdvancingSessions implements AssetUploadSessionRepositoryInterface
{
    public function __construct(
        private readonly FakeUploadSessionRepository $inner,
        private readonly int $raceSessionId,
    ) {
    }

    public function insert(AssetUploadSession $session): AssetUploadSession
    {
        return $this->inner->insert($session);
    }

    public function update(AssetUploadSession $session): void
    {
        $this->inner->update($session);
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetUploadSession $next): bool
    {
        return $this->inner->updateWhenStatus($id, $expected, $next);
    }

    public function findById(int $id): ?AssetUploadSession
    {
        return $this->inner->findById($id);
    }

    public function findByIdForOwner(int $id, int $userId): ?AssetUploadSession
    {
        $stale = $this->inner->findByIdForOwner($id, $userId);

        if ($stale !== null && $id === $this->raceSessionId && $stale->status === UploadStatus::UPLOADED) {
            // The concurrent worker's write: the stored row moves on while
            // we hand back the (now stale) entity the command just read.
            $this->inner->update($stale->withStatus(UploadStatus::QUARANTINED));
        }

        return $stale;
    }

    public function findActiveByUser(int $userId): array
    {
        return $this->inner->findActiveByUser($userId);
    }

    public function purgeExpired(string $olderThanDatetime): int
    {
        return $this->inner->purgeExpired($olderThanDatetime);
    }
    public function findExpiredPreCompletion(string $cutoff): array
    {
        return $this->inner->findExpiredPreCompletion($cutoff);
    }

    public function deleteOneIfStillExpired(int $id, string $cutoff): bool
    {
        return $this->inner->deleteOneIfStillExpired($id, $cutoff);
    }
}

/**
 * Scripted gateway: the STORED VERSION row advances right after any read
 * of it (AST-DC-02 version-row race). Session reads stay plain.
 */
final class ConcurrentAdvancingVersions implements AssetUploadSessionRepositoryInterface
{
    public function __construct(
        private readonly FakeUploadSessionRepository $inner,
        private readonly FakeAssetVersionRepository $versions,
        private readonly int $raceVersionId,
    ) {
    }

    public function insert(AssetUploadSession $session): AssetUploadSession
    {
        return $this->inner->insert($session);
    }

    public function update(AssetUploadSession $session): void
    {
        $this->inner->update($session);
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetUploadSession $next): bool
    {
        return $this->inner->updateWhenStatus($id, $expected, $next);
    }

    public function findById(int $id): ?AssetUploadSession
    {
        return $this->inner->findById($id);
    }

    public function findByIdForOwner(int $id, int $userId): ?AssetUploadSession
    {
        return $this->inner->findByIdForOwner($id, $userId);
    }

    public function findActiveByUser(int $userId): array
    {
        return $this->inner->findActiveByUser($userId);
    }

    public function purgeExpired(string $olderThanDatetime): int
    {
        return $this->inner->purgeExpired($olderThanDatetime);
    }
    public function findExpiredPreCompletion(string $cutoff): array
    {
        return $this->inner->findExpiredPreCompletion($cutoff);
    }

    public function deleteOneIfStillExpired(int $id, string $cutoff): bool
    {
        return $this->inner->deleteOneIfStillExpired($id, $cutoff);
    }
}

/**
 * Scripted gateway: version reads hand back the stale pre-advance entity
 * while the stored row is already advanced (paired with the session
 * gateway above).
 */
final class StaleVersionReader implements \Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface
{
    public function __construct(
        private readonly FakeAssetVersionRepository $inner,
        private readonly int $raceVersionId,
    ) {
    }

    public function insert(\Modules\Asset\Domain\Entities\AssetVersion $version): \Modules\Asset\Domain\Entities\AssetVersion
    {
        return $this->inner->insert($version);
    }

    public function update(\Modules\Asset\Domain\Entities\AssetVersion $version): void
    {
        $this->inner->update($version);
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, \Modules\Asset\Domain\Entities\AssetVersion $next): bool
    {
        return $this->inner->updateWhenStatus($id, $expected, $next);
    }

    public function findById(int $id): ?\Modules\Asset\Domain\Entities\AssetVersion
    {
        $stale = $this->inner->findById($id);

        if ($stale !== null && $id === $this->raceVersionId && $stale->status === UploadStatus::UPLOADED) {
            // The concurrent worker's write happens while we hand back the
            // stale pre-advance entity.
            $this->inner->update($stale->withStatus(UploadStatus::QUARANTINED));
        }

        return $stale;
    }

    public function findLatestByAssetId(int $assetId): ?\Modules\Asset\Domain\Entities\AssetVersion
    {
        return $this->inner->findLatestByAssetId($assetId);
    }

    public function findLatestByAssetIds(array $assetIds): array
    {
        return $this->inner->findLatestByAssetIds($assetIds);
    }

    public function countByAssetIds(array $assetIds): array
    {
        return $this->inner->countByAssetIds($assetIds);
    }

    public function listByAssetId(int $assetId): array
    {
        return $this->inner->listByAssetId($assetId);
    }

    public function findByIdForOwner(int $versionId, int $ownerId): ?\Modules\Asset\Domain\Entities\AssetVersion
    {
        return $this->inner->findByIdForOwner($versionId, $ownerId);
    }

    public function objectKeyExists(string $objectKey): bool
    {
        return $this->inner->objectKeyExists($objectKey);
    }

    public function nextVersionNumberFor(int $assetId): int
    {
        return $this->inner->nextVersionNumberFor($assetId);
    }
}

/**
 * Scripted gateway: the session row vanishes (purge) right after the
 * owner-scoped read (AST-DC-08 vanish race).
 */
final class VanishingSessions implements AssetUploadSessionRepositoryInterface
{
    public function __construct(
        private readonly FakeUploadSessionRepository $inner,
        private readonly int $targetId,
    ) {
    }

    public function insert(AssetUploadSession $session): AssetUploadSession
    {
        return $this->inner->insert($session);
    }

    public function update(AssetUploadSession $session): void
    {
        $this->inner->update($session);
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetUploadSession $next): bool
    {
        return $this->inner->updateWhenStatus($id, $expected, $next);
    }

    public function findById(int $id): ?AssetUploadSession
    {
        return $this->inner->findById($id);
    }

    public function findByIdForOwner(int $id, int $userId): ?AssetUploadSession
    {
        $stale = $this->inner->findByIdForOwner($id, $userId);

        if ($stale !== null && $id === $this->targetId) {
            $this->inner->purgeOne($this->targetId);
        }

        return $stale;
    }

    public function findActiveByUser(int $userId): array
    {
        return $this->inner->findActiveByUser($userId);
    }

    public function purgeExpired(string $olderThanDatetime): int
    {
        return $this->inner->purgeExpired($olderThanDatetime);
    }
    public function findExpiredPreCompletion(string $cutoff): array
    {
        return $this->inner->findExpiredPreCompletion($cutoff);
    }

    public function deleteOneIfStillExpired(int $id, string $cutoff): bool
    {
        return $this->inner->deleteOneIfStillExpired($id, $cutoff);
    }
}

/**
 * Scripted gateway over the REAL repository: after the FIRST CAS write
 * (initiated -> uploading) lands, the row is purged — the completion
 * transaction's CAS then refuses, and the REAL database must roll the
 * version insert back (AST-DC-08 mid-flight purge race).
 */
final class PurgeAfterFirstWriteSessions implements AssetUploadSessionRepositoryInterface
{
    private bool $firstWriteSeen = false;

    public function __construct(
        private readonly AssetUploadSessionRepository $inner,
        private readonly int $targetId,
    ) {
    }

    public function insert(AssetUploadSession $session): AssetUploadSession
    {
        return $this->inner->insert($session);
    }

    public function update(AssetUploadSession $session): void
    {
        $this->inner->update($session);
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetUploadSession $next): bool
    {
        $applied = $this->inner->updateWhenStatus($id, $expected, $next);

        if ($applied && $id === $this->targetId && ! $this->firstWriteSeen) {
            $this->firstWriteSeen = true;

            db()->table('asset_upload_sessions')->where('id', $id)->delete();
        }

        return $applied;
    }

    public function findById(int $id): ?AssetUploadSession
    {
        return $this->inner->findById($id);
    }

    public function findByIdForOwner(int $id, int $userId): ?AssetUploadSession
    {
        return $this->inner->findByIdForOwner($id, $userId);
    }

    public function findActiveByUser(int $userId): array
    {
        return $this->inner->findActiveByUser($userId);
    }

    public function purgeExpired(string $olderThanDatetime): int
    {
        return $this->inner->purgeExpired($olderThanDatetime);
    }
    public function findExpiredPreCompletion(string $cutoff): array
    {
        return $this->inner->findExpiredPreCompletion($cutoff);
    }

    public function deleteOneIfStillExpired(int $id, string $cutoff): bool
    {
        return $this->inner->deleteOneIfStillExpired($id, $cutoff);
    }
}
