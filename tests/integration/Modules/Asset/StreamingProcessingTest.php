<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\Exceptions\AssetRejected;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Tests\Support\Asset\FakeAssetRepository;
use Tests\Support\Asset\FakeAssetScanResultRepository;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FakeRejectingScanner;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * S3-M03 (work order §5; AST-S3-05/06): the PROCESSING path is
 * stream/file-based END-TO-END — over the REAL commands (initiate →
 * complete → process) and a spy-wrapped REAL local adapter:
 *
 *   - NO whole-body get() anywhere on the processing path;
 *   - ONE bounded materialization serves BOTH the scanner and the
 *     validated-stage content gate (the old code materialized for the
 *     scanner and then did a FULL-BODY get() for the content gate);
 *   - releaseLocalPath fires on success AND on the scanner-reject
 *     throw path (the finally);
 *   - the version facts (measured checksum/size/content type) stay
 *     byte-identical to the bytes-lane expectations (CF-01 preserved).
 *
 * @covers S3-M03 (AST-S3-05/06)
 */
final class StreamingProcessingTest extends TestCase
{
    private const SFNT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private FakeUploadSessionRepository $sessions;

    private FakeAssetRepository $assets;

    private FakeAssetVersionRepository $versions;

    private FakeAssetScanResultRepository $scans;

    private SpyLocalStorage $storage;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir  = sys_get_temp_dir() . '/fontmarket-s3m03-' . bin2hex(random_bytes(4));
        $this->sessions = new FakeUploadSessionRepository();
        $this->assets   = new FakeAssetRepository();
        $this->versions = new FakeAssetVersionRepository();
        $this->scans    = new FakeAssetScanResultRepository();
        $this->storage  = new SpyLocalStorage(new LocalFilesystemAdapter($this->baseDir));
        $this->outbox   = new SpyOutbox();
        $this->audit    = new SpyAuditWriter();

        SpyLocalStorage::reset();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);
        SpyLocalStorage::reset();

        parent::tearDown();
    }

    public function testTheProcessingPathNeverUsesAWholeBodyGet(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        $temp = tempnam(sys_get_temp_dir(), 'fm-s3m03-proxied-');
        file_put_contents($temp, self::SFNT_BYTES);

        $this->completeCommand()->handle($actor, (int) $session->id, $temp);
        $ready = $this->processCommand()->handle($actor, (int) $session->id);

        self::assertSame(UploadStatus::READY->value, $ready->status->value);

        // THE invariant (AST-S3-05): the whole processing tail never
        // ferried the object as a PHP string.
        self::assertSame(0, SpyLocalStorage::$getCalls, 'The processing path never calls whole-body get().');
        self::assertSame(1, SpyLocalStorage::$localReadablePathCalls, 'Exactly ONE bounded materialization served the scanner AND the content gate.');

        // The finally released the materialization (local adapter: no-op
        // release of the live object — the CALL is the proof the finally ran).
        self::assertGreaterThanOrEqual(1, SpyLocalStorage::$releaseCalls, 'releaseLocalPath fired (AST-DC-04 finally).');

        // CF-01 facts preserved from the streamed measurement.
        $promoted = $this->versions->findById((int) $ready->versionId);
        self::assertSame(hash('sha256', self::SFNT_BYTES), $promoted->checksumSha256, 'The measured checksum still matches the material.');
        self::assertSame(strlen(self::SFNT_BYTES), $promoted->sizeBytes);
        self::assertSame('font/otf', $promoted->contentType);

        unlink($temp);
    }

    public function testTheDirectCompletionAlsoAvoidsTheWholeBodyRead(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        // The browser PUT landed at the staging key (through the storage
        // seam, never through PHP).
        $this->storage->put($session->stagingKey->value, self::SFNT_BYTES, 'application/octet-stream');

        $completed = $this->completeCommand()->handle($actor, (int) $session->id);

        self::assertSame(UploadStatus::UPLOADED->value, $completed->status->value);
        self::assertSame(0, SpyLocalStorage::$getCalls, 'The direct-completion verification read is stream/file-based (no get()).');

        $ready = $this->processCommand()->handle($actor, (int) $session->id);
        self::assertSame(UploadStatus::READY->value, $ready->status->value);

        $promoted = $this->versions->findById((int) $ready->versionId);
        self::assertSame(hash('sha256', self::SFNT_BYTES), $promoted->checksumSha256);
        self::assertSame(0, SpyLocalStorage::$getCalls, 'The full direct lifecycle never used a whole-body string.');
    }

    public function testAScannerFailureReleasesTheMaterializationAndStaysNonReady(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        $temp = tempnam(sys_get_temp_dir(), 'fm-s3m03-proxied-');
        file_put_contents($temp, self::SFNT_BYTES);

        $this->completeCommand()->handle($actor, (int) $session->id, $temp);

        try {
            $this->processCommand(new FakeRejectingScanner())->handle($actor, (int) $session->id);
            self::fail('A rejecting scanner must throw AssetRejected.');
        } catch (AssetRejected) {
            // the scanning -> rejected fail path
        }

        // The finally STILL released the materialization on the throw path.
        self::assertGreaterThanOrEqual(1, SpyLocalStorage::$releaseCalls, 'The scanner-reject throw path releases the temp file (finally).');
        self::assertSame(0, SpyLocalStorage::$getCalls);

        // Non-ready: a rejected version can never become ready (STR-006).
        $stored = $this->sessions->findById((int) $session->id);
        self::assertSame(UploadStatus::REJECTED->value, $stored->status->value);

        unlink($temp);
    }

    // ----------------------------------------------------------------
    // Command builders (the SealedCompletionTest wiring)
    // ----------------------------------------------------------------

    private function initiateCommand(): InitiateUploadSession
    {
        return new InitiateUploadSession($this->sessions, new FixedClock());
    }

    private function completeCommand(): CompleteUploadSession
    {
        return new CompleteUploadSession(
            $this->sessions,
            $this->assets,
            $this->versions,
            $this->storage,
            new BasicAssetValidator(),
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    private function processCommand(?AssetScannerInterface $scanner = null): ProcessUploadSession
    {
        return new ProcessUploadSession(
            $this->sessions,
            $this->versions,
            $this->assets,
            $this->scans,
            $scanner ?? new NoopAssetScanner(),
            new BasicAssetValidator(),
            $this->storage,
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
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
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($dir);
    }
}

/**
 * Spy over the REAL local adapter (composition — LocalFilesystemAdapter
 * is final): counts the whole-body get() lane (must stay ZERO on the
 * processing path), the bounded materialization seam, and the release
 * seam. Every operation delegates to the real adapter.
 */
final class SpyLocalStorage implements StorageAdapterInterface
{
    public static int $getCalls = 0;

    public static int $localReadablePathCalls = 0;

    public static int $releaseCalls = 0;

    public function __construct(private readonly LocalFilesystemAdapter $inner)
    {
    }

    public static function reset(): void
    {
        self::$getCalls = 0;
        self::$localReadablePathCalls = 0;
        self::$releaseCalls = 0;
    }

    public function get(string $objectKey): ?string
    {
        self::$getCalls++;

        return $this->inner->get($objectKey);
    }

    public function localReadablePath(string $objectKey): string
    {
        self::$localReadablePathCalls++;

        return $this->inner->localReadablePath($objectKey);
    }

    public function releaseLocalPath(string $path): void
    {
        self::$releaseCalls++;

        $this->inner->releaseLocalPath($path);
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        $this->inner->readToStream($objectKey, $destination, $maxBytes);
    }

    public function bucketName(): string
    {
        return $this->inner->bucketName();
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $this->inner->put($objectKey, $bytes, $contentType);
    }

    public function exists(string $objectKey): bool
    {
        return $this->inner->exists($objectKey);
    }

    public function delete(string $objectKey): void
    {
        $this->inner->delete($objectKey);
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        $this->inner->copy($sourceKey, $targetKey, $options);
    }

    public function sizeBytes(string $objectKey): ?int
    {
        return $this->inner->sizeBytes($objectKey);
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        return $this->inner->presign($objectKey, $method, $ttlSeconds);
    }
}
