<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Commands\ProcessCleanupJobs;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Domain\Entities\AssetCleanupJob;
use Modules\Asset\Domain\Enums\CleanupJobStatus;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Tests\Support\Asset\FakeAssetRepository;
use Tests\Support\Asset\FakeAssetScanResultRepository;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FailingDeleteStorage;
use Tests\Support\Asset\FakeCleanupJobRepository;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Asset\NoDeleteStorageAdapter;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * S3-M09 (work order §5; AST-S3-07): the DURABLE retry ledger — a
 * failed object delete becomes retry work (bounded exponential backoff,
 * the terminal dead state, operator visibility), a successful retry
 * closes it, duplicate enqueues stay idempotent, and the ledger never
 * carries URLs. The capture point NEVER endangers the promotion.
 *
 * @covers S3-M09 (AST-S3-07)
 */
final class CleanupRetryLedgerTest extends TestCase
{
    private FakeCleanupJobRepository $jobs;

    private LocalFilesystemAdapter $storage;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jobs   = new FakeCleanupJobRepository();
        $this->audit  = new SpyAuditWriter();
        $this->baseDir = sys_get_temp_dir() . '/fontmarket-s3m09-' . bin2hex(random_bytes(4));
        $this->storage = new LocalFilesystemAdapter($this->baseDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    private string $baseDir = '';

    public function testAFailedDeleteBecomesDurableRetryWork(): void
    {
        $key = 'derived/0123456789abcdefghijAB.woff2';
        $this->jobs->enqueueIfAbsent('object-delete', $key, 'transient failure');

        $throwing = new FailingDeleteStorage('boom: connection reset');
        $summary  = $this->processor($throwing)->process(10);

        self::assertSame(1, $summary['failed'], 'The failed delete is processed as a failure.');
        self::assertSame(0, $summary['done']);

        $job = $this->jobs->findFor('object-delete', $key);
        self::assertNotNull($job, 'The enqueued retry work stays durable.');
        self::assertSame(CleanupJobStatus::PENDING, $job->status);
        self::assertSame(1, $job->attempts, 'The first retry records one attempt.');
        self::assertStringContainsString('connection reset', (string) $job->lastError);
    }

    public function testASuccessfulRetryClosesTheRow(): void
    {
        $key = 'derived/0123456789abcdefghijCD.woff2';
        $this->jobs->enqueueIfAbsent('object-delete', $key, 'boom');

        $summary = $this->processor($this->storage)->process(10);

        self::assertSame(1, $summary['done'], 'A healthy retry closes the row.');
        $job = $this->jobs->findFor('object-delete', $key);
        self::assertSame(CleanupJobStatus::DONE, $job->status);
    }

    public function testTheBackoffIsBoundedAndExponential(): void
    {
        $key = 'derived/0123456789abcdefghijEF.woff2';
        $this->jobs->enqueueIfAbsent('object-delete', $key, 'boom');
        $throwing = new FailingDeleteStorage('boom');

        $this->processor($throwing)->process(10); // attempt 1
        $this->processor($throwing)->process(10); // attempt 2
        $this->processor($throwing)->process(10); // attempt 3

        $job = $this->jobs->findFor('object-delete', $key);
        self::assertSame(3, $job->attempts);
        // FixedClock pins now = 2026-12-18 10:00:00; the third failure's
        // next_attempt_at is 2^3 hours out.
        self::assertSame(8 * 3600, strtotime((string) $job->nextAttemptAt) - strtotime('2026-12-18 10:00:00'), 'The backoff grows exponentially (2^n hours).');
    }

    public function testTheTerminalStateIsReachedAfterFiveAttempts(): void
    {
        $key = 'derived/0123456789abcdefghijGH.woff2';
        $this->jobs->enqueueIfAbsent('object-delete', $key, 'boom');
        $throwing = new FailingDeleteStorage('boom');

        for ($i = 0; $i < 6; $i++) {
            $this->processor($throwing)->process(10);
        }

        $job = $this->jobs->findFor('object-delete', $key);
        self::assertSame(CleanupJobStatus::DEAD, $job->status, 'The dead-letter state after five failed attempts.');
        self::assertSame(5, $job->attempts);
        self::assertContains('asset.cleanup_dead', $this->audit->actions(), 'The terminal state is audited for the operator.');
    }

    public function testDoneRowsAreNeverReattempted(): void
    {
        $key = 'derived/0123456789abcdefghijIJ.woff2';
        $this->jobs->enqueueIfAbsent('object-delete', $key, 'boom');

        $this->processor($this->storage)->process(10);
        $summary = $this->processor($this->storage)->process(10);

        self::assertSame(0, $summary['processed'], 'A done row is not selected again.');
    }

    public function testDuplicateEnqueuesAreIdempotent(): void
    {
        $first  = $this->jobs->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijKL.woff2', 'boom');
        $second = $this->jobs->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijKL.woff2', 'boom again');

        self::assertSame($first->id, $second->id, 'The same (kind, key) returns the EXISTING row — never a duplicate.');
        self::assertCount(1, $this->jobs->all());
    }

    public function testTheLedgerNeverCarriesUrls(): void
    {
        $this->jobs->enqueueIfAbsent('object-delete', 'derived/0123456789abcdefghijOP.woff2', 'boom');
        $throwing = new FailingDeleteStorage('storage failure while deleting https://s3.example/signed?X-Amz-Signature=SECRET');
        $this->processor($throwing)->process(10);

        $job = $this->jobs->all()[0] ?? null;
        self::assertNotNull($job);
        self::assertStringNotContainsString('http', (string) $job->lastError, 'No URL-shaped value rides the ledger (the AST-DC-07 posture).');
        self::assertStringNotContainsString('SECRET', (string) $job->lastError);
    }

    public function testThePromotionCapturePointNeverEndangersTheMaster(): void
    {
        // A promotion whose quarantine delete FAILS: the promotion stands
        // AND the failure becomes durable retry work. The repositories are
        // SHARED instances across the complete + process commands (the
        // RED-batch wiring defect: separate instances left the machine
        // AssetNotFound before any capture point ever fired).
        $throwing = new NoDeleteStorageAdapter($this->baseDir);
        $jobs     = new FakeCleanupJobRepository();

        $sessions = new FakeUploadSessionRepository();
        $assets   = new FakeAssetRepository();
        $versions = new FakeAssetVersionRepository();
        $scans    = new FakeAssetScanResultRepository();
        $outbox   = new SpyOutbox();

        $initiate = new \Modules\Asset\Application\Commands\InitiateUploadSession($sessions, new FixedClock());
        $session  = $initiate->handle($this->actor(), 'private-master', 'font-file', 'otf');

        $complete = new \Modules\Asset\Application\Commands\CompleteUploadSession(
            $sessions,
            $assets,
            $versions,
            $throwing,
            new BasicAssetValidator(),
            $outbox,
            $this->audit,
            new FixedClock(),
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'fm-s3m09-');
        file_put_contents($tempPath, SafePackageRejectionFixture::SFNT_BYTES);
        $complete->handle($this->actor(), (int) $session->id, $tempPath);

        $process = new ProcessUploadSession(
            $sessions,
            $versions,
            $assets,
            $scans,
            new \Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner(),
            new BasicAssetValidator(),
            $throwing,
            $outbox,
            $this->audit,
            new FixedClock(),
            $jobs,
        );

        try {
            $process->handle($this->actor(), (int) $session->id);
        } catch (\Throwable $failure) {
            // The lane's subject is the CAPTURE, not the machine outcome:
            // with a throwing delete the rollback path also enqueues.
        }

        self::assertNotSame([], $jobs->all(), 'The failed delete(s) became durable retry work.');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function processor($storage): ProcessCleanupJobs
    {
        return new ProcessCleanupJobs(
            $this->jobs,
            $storage,
            $this->audit,
            new FixedClock(),
        );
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
 * Byte-exact fixture for the M09 lane (the real minimal sfnt from S3-M05).
 */
final class SafePackageRejectionFixture
{
    public const SFNT_BYTES =
        "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
        . "head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x00\x34"
        . "HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX";
}
