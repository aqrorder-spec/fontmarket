<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\Exceptions\AssetRejected;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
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
 * S3-M05 (work order §5): the safe package processor through the REAL
 * machine — an unsafe archive package is rejected on the
 * validated -> rejected path (never ready, reason recorded, bytes
 * quarantined/private), and the machine stays recoverable: a fresh
 * session with valid material still reaches ready.
 *
 * The REAL rule validator + REAL local storage adapter + repository
 * fakes (the UploadLifecycleWithFakesTest construction pattern).
 *
 * @covers S3-M05 (machine integration)
 */
final class SafePackageRejectionTest extends TestCase
{
    /** Real minimal sfnt — the recoverability lane's valid material. */
    private const SFNT_BYTES =
        "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
        . "head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x00\x34"
        . "HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX";

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = sys_get_temp_dir() . '/fontmarket-s3m05-' . bin2hex(random_bytes(4));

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

    public function testAnUnsafeArchivePackageIsRejectedNeverReadyAndTheMachineRecovers(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        // ---- the evil package: a traversal ZIP as a source bundle ----
        $evilSessionId = $this->initiate($actor, 'private-master', 'source-bundle', 'zip');
        $this->writeTempFile($this->traversalZip(), $evilPath);

        $complete = $this->completeCommand();
        $complete->handle($actor, $evilSessionId, $evilPath);

        try {
            $this->processCommand()->handle($actor, $evilSessionId);
            self::fail('A traversal archive must be rejected at the content gate.');
        } catch (AssetRejected $rejected) {
            self::assertStringContainsString('unsafe path', implode(' ', $rejected->violations));
        }

        $evilSession = $this->sessions->findById($evilSessionId);
        self::assertSame(UploadStatus::REJECTED->value, $evilSession->status->value, 'The session walks validated -> rejected.');
        self::assertStringContainsString('unsafe path', (string) $evilSession->outcomeReason, 'The recorded reason carries the typed violation.');

        $evilVersion = $this->versions->findById((int) $evilSession->versionId);
        self::assertFalse($evilVersion->isReady(), 'Never ready.');
        self::assertTrue($evilVersion->objectKey->isQuarantined(), 'The original package stays in the quarantine root (private, never promoted).');
        self::assertTrue($this->storage->exists($evilVersion->objectKey->value), 'The quarantined bytes remain (audit/recovery material).');

        // ---- recoverability: a fresh session with valid font material ----
        $goodSessionId = $this->initiate($actor, 'private-master', 'font-file', 'otf');
        $this->writeTempFile(self::SFNT_BYTES, $goodPath);

        $complete->handle($actor, $goodSessionId, $goodPath);
        $good = $this->processCommand()->handle($actor, $goodSessionId);

        self::assertSame(UploadStatus::READY->value, $good->status->value, 'The machine never wedges after a deep-gate rejection.');

        $goodVersion = $this->versions->findById((int) $good->versionId);
        self::assertTrue($goodVersion->isReady());
        self::assertStringStartsWith('private-master/', $goodVersion->objectKey->value, 'The promoted master lands under the private root.');
    }

    // ----------------------------------------------------------------
    // Command builders (the UploadLifecycleWithFakesTest pattern)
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

    private function processCommand(): ProcessUploadSession
    {
        return new ProcessUploadSession(
            $this->sessions,
            $this->versions,
            $this->assets,
            $this->scans,
            new NoopAssetScanner(),
            new BasicAssetValidator(),
            $this->storage,
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    private function initiate(
        \Common\Authorization\ActorContext $actor,
        string $finalClass,
        string $kind,
        string $extension,
    ): int {
        $session = $this->initiateCommand()->handle(
            $actor,
            finalClass: $finalClass,
            kind: $kind,
            extension: $extension,
        );

        return (int) $session->id;
    }

    private function writeTempFile(string $bytes, ?string &$path): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fm-s3m05-');

        file_put_contents($path, $bytes);
    }


    /** A stored ZIP whose single entry declares a traversal path (built with pack(), no ext-zip). */
    private function traversalZip(): string
    {
        $name    = '../evil.txt';
        $content = 'x';

        $local = "PK\x03\x04"
            . pack('v', 0x0A) . pack('v', 0) . pack('v', 0) . "\x00\x00\x00\x00"
            . pack('V', crc32($content)) . pack('V', strlen($content)) . pack('V', strlen($content))
            . pack('v', strlen($name)) . pack('v', 0)
            . $name . $content;

        $central = "PK\x01\x02"
            . pack('v', 0x031E) . pack('v', 0x0A) . pack('v', 0) . pack('v', 0)
            . "\x00\x00\x00\x00"
            . pack('V', crc32($content)) . pack('V', strlen($content)) . pack('V', strlen($content))
            . pack('v', strlen($name)) . pack('v', 0) . pack('v', 0)
            . pack('v', 0) . pack('v', 0)
            . pack('V', 0x81A40000) . pack('V', 0)
            . $name;

        return $local . $central . "PK\x05\x06"
            . pack('v', 0) . pack('v', 0) . pack('v', 1) . pack('v', 1)
            . pack('V', strlen($central)) . pack('V', strlen($local)) . pack('v', 0);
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
