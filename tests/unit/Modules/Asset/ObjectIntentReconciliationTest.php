<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Commands\GeneratePreviewDerivative;
use Modules\Asset\Application\Commands\ProcessCleanupJobs;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Application\Commands\ReconcileObjectIntents;
use Modules\Asset\Domain\Entities\AssetPreviewDerivative;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\CleanupJobStatus;
use Modules\Asset\Domain\Enums\ObjectIntentState;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Asset\Domain\ValueObjects\PreviewPolicy;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Tests\Support\Asset\FakeAssetRepository;
use Tests\Support\Asset\FakeAssetScanResultRepository;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FakeCleanupJobRepository;
use Tests\Support\Asset\FakeObjectIntentRepository;
use Tests\Support\Asset\FakePreviewDerivativeRepository;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Asset\FakeWoff2Toolchain;
use Tests\Support\Asset\FailingDeleteStorage;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * S3-M12 (re-audit work order §5): the COMPLETE orphan reconciliation —
 * the two crash windows (the sealed-copy rollback, the preview insert
 * failure) leave DURABLE intent rows; the reconciler finds the orphan
 * candidates past grace, re-checks references BEFORE scheduling any
 * delete, never schedules referenced material, is idempotent + bounded +
 * grace-honoring + inventory-fail-closed; the cleanup processor refuses
 * a delete whose object has become referenced.
 *
 * @covers S3-M12
 */
final class ObjectIntentReconciliationTest extends TestCase
{
    private const MASTER_KEY = 'private-master/0123456789abcdefghijkM.woff2';

    private const MASTER_BYTES =
        "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
        . "head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x00\x34"
        . "HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX";

    private FakeObjectIntentRepository $intents;

    private FakeCleanupJobRepository $jobs;

    private FakeAssetVersionRepository $versions;

    private FakePreviewDerivativeRepository $derivatives;

    private SpyAuditWriter $audit;

    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->intents     = new FakeObjectIntentRepository();
        $this->jobs        = new FakeCleanupJobRepository();
        $this->versions    = new FakeAssetVersionRepository();
        $this->derivatives = new FakePreviewDerivativeRepository();
        $this->audit       = new SpyAuditWriter();
        $this->baseDir     = sys_get_temp_dir() . '/fontmarket-s3m12-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The capture: the sealed-copy rollback window
    // ----------------------------------------------------------------

    public function testSealedObjectIsRecordedWhenUploadTransactionRollsBack(): void
    {
        $sessions = new FakeUploadSessionRepository();
        $assets   = new FakeAssetRepository();
        $versions = new PromotionConflictingVersions(new FakeAssetVersionRepository());
        $scans    = new FakeAssetScanResultRepository();
        $outbox   = new SpyOutbox();
        $storage  = new LocalFilesystemAdapter($this->baseDir);

        $initiate = new \Modules\Asset\Application\Commands\InitiateUploadSession($sessions, new FixedClock());
        $session  = $initiate->handle($this->actor(), 'private-master', 'font-file', 'otf');

        $complete = new \Modules\Asset\Application\Commands\CompleteUploadSession(
            $sessions,
            $assets,
            $versions,
            $storage,
            new BasicAssetValidator(),
            $outbox,
            $this->audit,
            new FixedClock(),
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'fm-s3m12-');
        file_put_contents($tempPath, self::MASTER_BYTES);
        $complete->handle($this->actor(), (int) $session->id, $tempPath);

        $process = new ProcessUploadSession(
            $sessions,
            $versions,
            $assets,
            $scans,
            new \Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner(),
            new BasicAssetValidator(),
            $storage,
            $outbox,
            $this->audit,
            new FixedClock(),
            $this->jobs,
            $this->intents,
        );

        try {
            $process->handle($this->actor(), (int) $session->id);
            self::fail('The forced CAS conflict must roll the promotion back.');
        } catch (\Throwable $failure) {
            // The lane's subject is the CAPTURE, not the machine outcome.
        }

        $rows = $this->intents->all();
        self::assertCount(1, $rows, 'The rolled-back sealed copy leaves exactly one durable intent.');
        self::assertSame('sealed-final', $rows[0]->intentKind, 'The intent kind is the sealed promotion target.');
        self::assertSame(ObjectIntentState::PENDING, $rows[0]->state, 'The intent stays pending for the reconciler.');
        self::assertNotNull($rows[0]->expectedVersionId, 'The parent reference is recorded on the intent.');
    }

    // ----------------------------------------------------------------
    // The capture: the preview insert-failure window
    // ----------------------------------------------------------------

    public function testPreviewObjectIsRecordedWhenDerivativeInsertFails(): void
    {
        $versionId = $this->stageReadyVersion($storage = new LocalFilesystemAdapter($this->baseDir));
        $pipeline  = new GeneratePreviewDerivative(
            new FailingInsertDerivativeRepository(new FakePreviewDerivativeRepository()),
            $this->versions,
            $storage,
            new FakeWoff2Toolchain('valid'),
            new PreviewPolicy(true),
            new BasicAssetValidator(),
            $this->audit,
            new FixedClock(),
            $this->intents,
        );

        try {
            $pipeline->handle($versionId);
            self::fail('The forced derivative-row insert failure must surface.');
        } catch (\RuntimeException $failure) {
            // The crash window: the derived object landed, the row did not.
        }

        $rows = $this->intents->all();
        self::assertCount(1, $rows, 'The successful-but-unrecorded derived object leaves a durable intent.');
        self::assertSame('preview-derivative', $rows[0]->intentKind, 'The intent kind is the preview derivative.');
        self::assertSame(ObjectIntentState::PENDING, $rows[0]->state, 'The intent stays pending for the reconciler.');
    }

    // ----------------------------------------------------------------
    // The reconciler: the orphan candidates + the reference re-check
    // ----------------------------------------------------------------

    public function testReconcilerFindsExpiredUnreferencedSealedObject(): void
    {
        $this->recordBackdatedIntent('sealed-final', 'private-master/0123456789abcdefghijA1.woff2');

        $summary = $this->reconciler()->reconcile(10);

        self::assertSame(1, $summary['checked'], 'The expired unreferenced sealed intent is a candidate.');
        self::assertSame(1, $summary['scheduled'], 'The orphan is scheduled through the durable cleanup ledger.');
        $job = $this->jobs->findFor('object-delete', 'private-master/0123456789abcdefghijA1.woff2');
        self::assertNotNull($job, 'The object-delete job is enqueued.');
        self::assertSame(CleanupJobStatus::PENDING, $job->status);
        self::assertSame(ObjectIntentState::CLEANUP_PENDING, $this->intents->all()[0]->state, 'The intent moves to cleanup_pending.');
    }

    public function testReconcilerNeverDeletesReferencedReadyObject(): void
    {
        $key = 'private-master/0123456789abcdefghijA2.woff2';
        $this->recordBackdatedIntent('sealed-final', $key);
        $this->stageReadyVersionAt($key);

        $summary = $this->reconciler()->reconcile(10);

        self::assertSame(0, $summary['scheduled'], 'A referenced ready master is NEVER scheduled for delete.');
        self::assertSame(1, $summary['referenced'], 'The re-check resolves the reference.');
        self::assertSame([], $this->jobs->all(), 'No cleanup job exists for the referenced object.');
        self::assertSame(ObjectIntentState::REFERENCED, $this->intents->all()[0]->state);
    }

    public function testReconcilerNeverDeletesReferencedPreviewDerivative(): void
    {
        $key = 'derived/0123456789abcdefghijA3.woff2';
        $this->recordBackdatedIntent('preview-derivative', $key);
        $this->stageGeneratedDerivativeAt($key);

        $summary = $this->reconciler()->reconcile(10);

        self::assertSame(0, $summary['scheduled'], 'A referenced generated derivative is NEVER scheduled for delete.');
        self::assertSame(1, $summary['referenced']);
        self::assertSame([], $this->jobs->all());
        self::assertSame(ObjectIntentState::REFERENCED, $this->intents->all()[0]->state);
    }

    public function testReconcilerRechecksReferenceBeforeDelete(): void
    {
        $key = 'private-master/0123456789abcdefghijA4.woff2';
        $this->recordBackdatedIntent('sealed-final', $key);

        // The reference appears AFTER the candidate existed (the crash
        // window's honest completion: the retry landed the reference).
        $this->stageReadyVersionAt($key);

        $summary = $this->reconciler()->reconcile(10);

        self::assertSame(0, $summary['scheduled'], 'The re-check cancels the delete.');
        self::assertSame([], $this->jobs->all(), 'No destructive work was scheduled for a now-referenced object.');
    }

    public function testReconcilerIsIdempotent(): void
    {
        $key = 'derived/0123456789abcdefghijA5.woff2';
        $this->recordBackdatedIntent('preview-derivative', $key);

        $first  = $this->reconciler()->reconcile(10);
        $second = $this->reconciler()->reconcile(10);

        self::assertSame(1, $first['scheduled']);
        self::assertSame(0, $second['checked'], 'A processed intent is never re-selected (no duplicate destructive action).');
        self::assertCount(1, $this->jobs->all(), 'One logical cleanup row, not two.');
    }

    public function testReconcilerUsesBoundedBatches(): void
    {
        $this->intents->now = '2026-12-18 08:00:00';

        for ($i = 0; $i < 30; $i++) {
            $this->intents->record('sealed-final', sprintf('private-master/%022dA6.woff2', $i), null);
        }

        $this->intents->now = '2026-12-18 10:00:00';

        $summary = $this->reconciler()->reconcile(10);

        self::assertSame(10, $summary['checked'], 'Only the bounded batch is processed per run.');
        self::assertCount(10, $this->jobs->all());
    }

    public function testReconcilerRespectsGracePeriod(): void
    {
        // Recorded at 09:30 — inside the 3600s grace window of the pinned
        // 10:00:00 now: a fresh intent is NOT orphan material yet.
        $this->intents->now = '2026-12-18 09:30:00';
        $this->intents->record('sealed-final', 'private-master/0123456789abcdefghijA7.woff2', null);
        $this->intents->now = '2026-12-18 10:00:00';

        $summary = $this->reconciler()->reconcile(10);

        self::assertSame(0, $summary['checked'], 'The grace window protects the in-flight intent.');
        self::assertSame([], $this->jobs->all());
        self::assertSame(ObjectIntentState::PENDING, $this->intents->all()[0]->state);
    }

    public function testInventoryFailureDoesNotTriggerMassDeletion(): void
    {
        $this->recordBackdatedIntent('sealed-final', 'private-master/0123456789abcdefghijA8.woff2');
        $this->intents->failFindPending = true;

        $caught = null;

        try {
            $this->reconciler()->reconcile(10);
        } catch (\RuntimeException $failure) {
            $caught = $failure;
        }

        self::assertNotNull($caught, 'The ledger scan failure propagates (fail-closed).');
        self::assertSame([], $this->jobs->all(), 'A failed inventory schedules ZERO deletes.');
    }

    // ----------------------------------------------------------------
    // The processor's pre-delete reference re-check
    // ----------------------------------------------------------------

    public function testTheCleanupProcessorRefusesAReferencedObject(): void
    {
        $key = 'private-master/0123456789abcdefghijA9.woff2';
        $this->stageReadyVersionAt($key);
        $this->jobs->enqueueIfAbsent('object-delete', $key, 'orphan reconciliation (pre-reference)');

        // The delete would THROW if attempted: the reference re-check must
        // refuse it BEFORE the storage seam is ever touched.
        $processor = new ProcessCleanupJobs(
            $this->jobs,
            new FailingDeleteStorage('boom: referenced delete'),
            $this->audit,
            new FixedClock(),
            $this->versions,
            $this->derivatives,
        );

        $summary = $processor->process(10);

        self::assertSame(1, $summary['skipped'], 'The referenced object is skipped, never deleted.');
        self::assertSame(0, $summary['failed'], 'The destructive delete was never attempted.');

        $job = $this->jobs->findFor('object-delete', $key);
        self::assertSame(CleanupJobStatus::DONE, $job->status, 'The skipped row closes as done.');
        self::assertStringContainsString('referenced', (string) $job->lastError, 'The skip note rides the row for the operator.');
        self::assertContains('asset.cleanup_referenced_skip', $this->audit->actions(), 'The refusal is audited.');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function reconciler(): ReconcileObjectIntents
    {
        return new ReconcileObjectIntents(
            $this->intents,
            $this->jobs,
            $this->versions,
            $this->derivatives,
            $this->audit,
            new FixedClock(),
            3600,
        );
    }

    private function recordBackdatedIntent(string $kind, string $key): void
    {
        $this->intents->now = '2026-12-18 08:00:00';
        $this->intents->record($kind, $key, 55);
        $this->intents->now = '2026-12-18 10:00:00';
    }

    /** Stage a READY version whose promoted object sits at the given key (the reference oracle's version side). */
    private function stageReadyVersionAt(string $finalKey): void
    {
        $staged = AssetVersion::uploaded(
            1,
            1,
            ObjectKey::fromString('quarantine-staging/0123456789abcdefghijkS.woff2'),
            7,
            'local',
        );
        $ready = $staged->promoteKey(
            ObjectKey::fromString($finalKey),
            'font/otf',
            hash('sha256', self::MASTER_BYTES),
            strlen(self::MASTER_BYTES),
            null,
        );

        $this->versions->insert($ready);
    }

    /** Stage the fixed READY master (bytes in the storage) for the preview pipeline lanes. */
    private function stageReadyVersion(LocalFilesystemAdapter $storage): int
    {
        $this->stageReadyVersionAt(self::MASTER_KEY);
        $storage->put(self::MASTER_KEY, self::MASTER_BYTES, 'font/otf');

        return 1; // the staged version's id (the fake assigns 1)
    }

    /** Stage a GENERATED derivative row at the given key (the reference oracle's derivative side). */
    private function stageGeneratedDerivativeAt(string $key): void
    {
        $this->derivatives->insert(new AssetPreviewDerivative(
            null,
            1,
            'woff2-subset',
            PreviewDerivativeStatus::GENERATED,
            $key,
            hash('sha256', self::MASTER_BYTES),
            strlen(self::MASTER_BYTES),
            'font/woff2',
            null,
            '2026-12-18 10:00:00',
            '2026-12-18 10:00:00',
        ));
    }

    private function actor(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(7, ['creator'], ['assets.upload']);
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}

/**
 * The versions double that LOSES the promotion's ready CAS (the
 * concurrent worker won the promotion — the deterministic sealed-copy
 * rollback for the capture lane). A DELEGATOR, not a subclass: the
 * fakes are final by repo convention.
 */
final class PromotionConflictingVersions implements \Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface
{
    public function __construct(private readonly FakeAssetVersionRepository $inner)
    {
    }

    public function updateWhenStatus(int $id, \Modules\Asset\Domain\Enums\UploadStatus $expected, AssetVersion $next): bool
    {
        if ($next->status === \Modules\Asset\Domain\Enums\UploadStatus::READY) {
            return false; // the CAS conflict at the promotion: the ready transaction rolls back
        }

        return $this->inner->updateWhenStatus($id, $expected, $next);
    }

    public function insert(AssetVersion $version): AssetVersion
    {
        return $this->inner->insert($version);
    }

    public function update(AssetVersion $version): void
    {
        $this->inner->update($version);
    }

    public function findById(int $id): ?AssetVersion
    {
        return $this->inner->findById($id);
    }

    public function findLatestByAssetId(int $assetId): ?AssetVersion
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

    public function findByIdForOwner(int $versionId, int $ownerId): ?AssetVersion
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
 * The derivatives double whose row INSERT fails (the preview crash
 * window: the derived object landed, the row did not). A DELEGATOR,
 * not a subclass: the fakes are final by repo convention.
 */
final class FailingInsertDerivativeRepository implements \Modules\Asset\Domain\Contracts\AssetPreviewDerivativeRepositoryInterface
{
    public function __construct(private readonly FakePreviewDerivativeRepository $inner)
    {
    }

    public function insert(AssetPreviewDerivative $derivative): AssetPreviewDerivative
    {
        throw new \RuntimeException('derivative row insert failed (the crash window)');
    }

    public function update(AssetPreviewDerivative $derivative): AssetPreviewDerivative
    {
        return $this->inner->update($derivative);
    }

    public function findForVersion(int $assetVersionId, string $kind): ?AssetPreviewDerivative
    {
        return $this->inner->findForVersion($assetVersionId, $kind);
    }

    public function findByObjectKey(string $objectKey): ?AssetPreviewDerivative
    {
        return $this->inner->findByObjectKey($objectKey);
    }

    public function findVersionIdsNeedingPreview(string $kind, int $limit): array
    {
        return $this->inner->findVersionIdsNeedingPreview($kind, $limit);
    }
}
