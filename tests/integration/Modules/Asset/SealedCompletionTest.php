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
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * S3-M02 (work order §5; AST-S3-01/AST-S3-04): the DIRECT completion +
 * immutable sealing contract, over the real commands and the real local
 * storage adapter (repository fakes — the UploadLifecycleWithFakesTest
 * wiring):
 *
 *   - the browser PUT landed at the staging key; completion verifies the
 *     stored object (existence, size via the HEAD seam, checksum) and
 *     SEALS the verified bytes under a NEW server-minted quarantine key;
 *   - the version row anchors the SEALED key, never the mutable staging
 *     key — so a re-PUT through a still-live presigned URL cannot mutate
 *     the accepted bytes;
 *   - the staging object is deleted at seal time (best-effort; the
 *     post-seal orphan is S3-M09's reconciliation input);
 *   - the proxied multipart path seals IDENTICALLY (API compat retained);
 *   - every failure class fails closed BEFORE a version row exists.
 *
 * @covers S3-M02
 */
final class SealedCompletionTest extends TestCase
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

        $this->baseDir  = sys_get_temp_dir() . '/fontmarket-s3m02-' . bin2hex(random_bytes(4));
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

    public function testDirectCompletionSealsTheVerifiedBytesUnderANewKey(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        // The browser PUT landed at the staging key (simulated: the client
        // writes through the storage seam, never through PHP).
        $this->storage->put($session->stagingKey->value, self::SFNT_BYTES, 'application/octet-stream');

        $completed = $this->completeCommand()->handle($actor, (int) $session->id);

        self::assertSame(UploadStatus::UPLOADED->value, $completed->status->value);

        $version = $this->versions->findById((int) $completed->versionId);
        self::assertNotNull($version);

        // The version anchors the SEALED key: a DIFFERENT server-minted
        // quarantine key — never the mutable staging key.
        self::assertNotSame($session->stagingKey->value, $version->objectKey->value, 'The version key is the sealed key, not the staging key.');
        self::assertTrue($version->objectKey->isQuarantined(), 'The sealed key stays in the quarantine root.');
        self::assertSame($this->storage->bucketName(), $version->storageBucket);

        // The sealed bytes exist and equal the verified bytes.
        self::assertTrue($this->storage->exists($version->objectKey->value));
        self::assertSame(self::SFNT_BYTES, $this->storage->get($version->objectKey->value));

        // The staging object was deleted at seal time — a re-PUT through a
        // still-live presigned URL cannot reach the accepted bytes.
        self::assertFalse($this->storage->exists($session->stagingKey->value), 'The staging object is removed at seal time.');

        // Processing reads ONLY the sealed key and promotes to the final root.
        $ready = $this->processCommand()->handle($actor, (int) $session->id);
        self::assertSame(UploadStatus::READY->value, $ready->status->value);

        $promoted = $this->versions->findById((int) $completed->versionId);
        self::assertStringStartsWith('private-master/', $promoted->objectKey->value);
        self::assertSame(self::SFNT_BYTES, $this->storage->get($promoted->objectKey->value));
    }

    public function testAStagingReputAfterSealingCannotMutateTheAcceptedBytes(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');
        $this->storage->put($session->stagingKey->value, self::SFNT_BYTES, 'application/octet-stream');

        $completed = $this->completeCommand()->handle($actor, (int) $session->id);
        $version   = $this->versions->findById((int) $completed->versionId);

        // The still-live presigned URL lets a client re-PUT the staging key
        // (the re-PUT lands, that is S3 semantics) — but the accepted bytes
        // are sealed under the version's key and are untouched.
        $this->storage->put($session->stagingKey->value, 'MUTATED-' . self::SFNT_BYTES, 'application/octet-stream');

        self::assertSame(self::SFNT_BYTES, $this->storage->get($version->objectKey->value), 'The sealed bytes cannot be mutated through the staging key (AST-S3-04).');

        // And processing still promotes the SEALED bytes.
        $this->processCommand()->handle($actor, (int) $session->id);
        $promoted = $this->versions->findById((int) $completed->versionId);
        self::assertSame(self::SFNT_BYTES, $this->storage->get($promoted->objectKey->value));
    }

    public function testAMissingStagedObjectFailsClosedWithNoVersionRow(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        // No browser PUT ever landed.
        try {
            $this->completeCommand()->handle($actor, (int) $session->id);
            self::fail('A missing staged object must reject completion.');
        } catch (AssetRejected $rejected) {
            self::assertStringContainsString('missing', $rejected->getMessage());
        }

        $stored = $this->sessions->findById((int) $session->id);
        self::assertSame(UploadStatus::FAILED->value, $stored->status->value);
        self::assertStringContainsString('missing', (string) $stored->outcomeReason);
        self::assertNull($stored->versionId, 'No version row exists for a failed transport.');
        self::assertSame([], $this->versions->rows, 'No version rows were created.');
    }

    public function testADirectChecksumMismatchFailsClosedWithNoVersionRow(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle(
            $actor,
            'private-master',
            'font-file',
            'otf',
            declaredChecksum: str_repeat('0', 64),
        );
        $this->storage->put($session->stagingKey->value, self::SFNT_BYTES, 'application/octet-stream');

        try {
            $this->completeCommand()->handle($actor, (int) $session->id);
            self::fail('A checksum mismatch must reject the direct upload.');
        } catch (AssetRejected $rejected) {
            self::assertStringContainsString('checksum', $rejected->getMessage());
        }

        $stored = $this->sessions->findById((int) $session->id);
        self::assertSame(UploadStatus::FAILED->value, $stored->status->value);
        self::assertNull($stored->versionId);
    }

    public function testTheSizeGateFiresBeforeTheBytesAreRead(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle(
            $actor,
            'private-master',
            'font-file',
            'otf',
            declaredSizeBytes: 9_999_999,
        );

        $bytes = str_repeat('A', 64);
        $this->storage->put($session->stagingKey->value, $bytes, 'application/octet-stream');

        $counting = new CountingStorage($this->storage);

        try {
            $command = new CompleteUploadSession(
                $this->sessions,
                $this->assets,
                $this->versions,
                $counting,
                new BasicAssetValidator(),
                $this->outbox,
                $this->audit,
                new FixedClock(),
            );
            $command->handle($actor, (int) $session->id);
            self::fail('A declared-size mismatch must reject the direct upload.');
        } catch (AssetRejected $rejected) {
            self::assertStringContainsString('declared size', $rejected->getMessage());
        }

        self::assertSame(0, $counting->getCalls, 'The size gate (the sizeBytes HEAD seam) fires BEFORE any byte read (AST-DC-06).');
        $stored = $this->sessions->findById((int) $session->id);
        self::assertSame(UploadStatus::FAILED->value, $stored->status->value);
    }

    public function testTheProxiedPathKeepsTheClassicAnchor(): void
    {
        $actor   = $this->actorContext(7, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        $temp = tempnam(sys_get_temp_dir(), 'fm-s3m02-proxied-');
        file_put_contents($temp, self::SFNT_BYTES);

        $completed = $this->completeCommand()->handle($actor, (int) $session->id, $temp);
        self::assertSame(UploadStatus::UPLOADED->value, $completed->status->value);

        // The PROXIED path needs no seal: no presigned URL ever pointed at
        // the staging key (the reuse hazard does not exist) — the version
        // keeps anchoring the staging key exactly as the frozen contract
        // describes, and the promotion owns the staging copy (AST-DC-03).
        $version = $this->versions->findById((int) $completed->versionId);
        self::assertSame($session->stagingKey->value, $version->objectKey->value, 'The proxied path anchors the staging key (API compatibility retained).');
        self::assertSame(self::SFNT_BYTES, $this->storage->get($version->objectKey->value));
        self::assertTrue($this->storage->exists($session->stagingKey->value), 'The staging object survives until promotion (AST-DC-03).');

        $this->processCommand()->handle($actor, (int) $session->id);
        $promoted = $this->versions->findById((int) $completed->versionId);
        self::assertStringStartsWith('private-master/', $promoted->objectKey->value);

        unlink($temp);
    }

    // ----------------------------------------------------------------
    // Command builders (the UploadLifecycleWithFakesTest wiring)
    // ----------------------------------------------------------------

    private function initiateCommand(?FixedClock $clock = null): InitiateUploadSession
    {
        return new InitiateUploadSession($this->sessions, $clock ?? new FixedClock());
    }

    private function completeCommand(?StorageAdapterInterface $storage = null): CompleteUploadSession
    {
        return new CompleteUploadSession(
            $this->sessions,
            $this->assets,
            $this->versions,
            $storage ?? $this->storage,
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
 * Storage decorator counting get() calls — proves the size gate fires
 * before the byte read (AST-DC-06).
 */
final class CountingStorage implements StorageAdapterInterface
{
    public int $getCalls = 0;

    public function __construct(private readonly StorageAdapterInterface $inner)
    {
    }

    public function bucketName(): string
    {
        return $this->inner->bucketName();
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $this->inner->put($objectKey, $bytes, $contentType);
    }

    public function get(string $objectKey): ?string
    {
        $this->getCalls++;

        return $this->inner->get($objectKey);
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

    public function localReadablePath(string $objectKey): string
    {
        return $this->inner->localReadablePath($objectKey);
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        $this->inner->readToStream($objectKey, $destination, $maxBytes);
    }

    public function releaseLocalPath(string $path): void
    {
        $this->inner->releaseLocalPath($path);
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
