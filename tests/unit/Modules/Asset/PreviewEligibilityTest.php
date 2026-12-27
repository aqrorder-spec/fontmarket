<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Commands\GeneratePreviewDerivative;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Asset\Domain\ValueObjects\PreviewPolicy;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FakePreviewDerivativeRepository;
use Tests\Support\Asset\FakeWoff2Toolchain;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * S3-M13-A (re-audit work order §6.1): the eligibility guard — the
 * preview pipeline's USE CASE itself must refuse non-ready versions,
 * non-font sources (the source-bundle zip), and unsupported formats
 * (pdf/png/unknown); a supported font master is processed; the
 * disabled-policy lane keeps its frozen semantics; and a DIRECT call
 * can never bypass the validation.
 *
 * @covers S3-M13 (the eligibility half)
 */
final class PreviewEligibilityTest extends TestCase
{
    private const MASTER_BYTES =
        "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
        . "head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x00\x34"
        . "HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX";

    private FakePreviewDerivativeRepository $derivatives;

    private FakeAssetVersionRepository $versions;

    private LocalFilesystemAdapter $storage;

    private SpyAuditWriter $audit;

    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir     = sys_get_temp_dir() . '/fontmarket-s3m13a-' . bin2hex(random_bytes(4));
        $this->derivatives = new FakePreviewDerivativeRepository();
        $this->versions    = new FakeAssetVersionRepository();
        $this->storage     = new LocalFilesystemAdapter($this->baseDir);
        $this->audit       = new SpyAuditWriter();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    public function testPreviewGenerationRequiresReadyVersion(): void
    {
        $versionId = $this->stageVersion('otf', UploadStatus::VALIDATED);

        $derivative = $this->pipeline()->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::UNAVAILABLE, $derivative->status, 'A non-ready version is never preview material.');
        self::assertStringContainsString('ready', (string) $derivative->reason, 'The refusal reason names the ready requirement.');
        self::assertNull($derivative->objectKey, 'No object is written for an ineligible source.');
    }

    public function testPreviewGenerationRequiresFontAssetClass(): void
    {
        // The source-bundle ZIP: a private class, a valid archive — but
        // NEVER preview material (the font-eligibility dimension).
        $versionId = $this->stageVersion('zip', UploadStatus::READY);

        $derivative = $this->pipeline()->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::UNAVAILABLE, $derivative->status, 'The source-bundle zip is refused.');
        self::assertStringContainsString('preview-eligible', (string) $derivative->reason, 'The refusal reason names the font eligibility.');
        self::assertNull($derivative->objectKey);
    }

    public function testPreviewGenerationRequiresSupportedFontMimeAndExtension(): void
    {
        foreach (['pdf', 'png'] as $extension) {
            $versionId = $this->stageVersion($extension, UploadStatus::READY);

            $derivative = $this->pipeline()->handle($versionId);

            self::assertSame(PreviewDerivativeStatus::UNAVAILABLE, $derivative->status, 'A non-font format is refused (' . $extension . ').');
            self::assertStringContainsString('preview-eligible', (string) $derivative->reason);
            self::assertNull($derivative->objectKey);
        }
    }

    public function testPreviewGenerationAcceptsSupportedFontMaster(): void
    {
        foreach (['otf', 'ttf'] as $extension) {
            $versionId = $this->stageVersion($extension, UploadStatus::READY, self::MASTER_BYTES);

            $derivative = $this->pipeline()->handle($versionId);

            self::assertSame(PreviewDerivativeStatus::GENERATED, $derivative->status, 'A supported font master is processed (' . $extension . ').');
            self::assertNotNull($derivative->objectKey);
            self::assertSame(FakeWoff2Toolchain::MINIMAL_WOFF2, $this->storage->get($derivative->objectKey), 'The derivative object round-trips.');
        }
    }

    public function testPreviewGenerationRespectsBinaryPreviewPolicy(): void
    {
        $versionId = $this->stageVersion('otf', UploadStatus::VALIDATED);

        $derivative = $this->pipeline(policy: new PreviewPolicy(false))->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::DISABLED, $derivative->status, 'The disabled policy keeps its frozen first-word semantics.');
        self::assertNull($derivative->objectKey);
    }

    public function testDirectUseCaseCallCannotBypassEligibility(): void
    {
        // Called DIRECTLY (not through the candidate query): a non-font
        // master is still refused by the use case's own guard.
        $versionId = $this->stageVersion('pdf', UploadStatus::READY);

        $derivative = $this->pipeline()->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::UNAVAILABLE, $derivative->status, 'The direct call cannot bypass the eligibility guard.');
        self::assertNull($derivative->objectKey, 'No toolchain lane ever ran for the ineligible source.');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function pipeline(?PreviewPolicy $policy = null): GeneratePreviewDerivative
    {
        return new GeneratePreviewDerivative(
            $this->derivatives,
            $this->versions,
            $this->storage,
            new FakeWoff2Toolchain('valid'),
            $policy ?? new PreviewPolicy(true),
            new BasicAssetValidator(),
            $this->audit,
            new FixedClock(),
        );
    }

    /** Stage a version row with the given extension + status; optionally materialize the master object. */
    private function stageVersion(string $extension, UploadStatus $status, ?string $bytes = null): int
    {
        // Distinct 22-char opaque ids per extension (fixed prefix + the extension's leading characters).
        $finalKey   = 'private-master/' . substr('0123456789abcdefghij' . $extension, 0, 22) . '.' . $extension;
        $stagingKey = 'quarantine-staging/' . substr('0123456789abcdefghiJ' . $extension, 0, 22) . '.' . $extension;

        $staged = AssetVersion::uploaded(1, 1, ObjectKey::fromString($stagingKey), 7, 'local');
        $ready  = $staged->promoteKey(ObjectKey::fromString($finalKey), 'font/' . $extension, hash('sha256', self::MASTER_BYTES), strlen(self::MASTER_BYTES), null);

        $stored = $this->versions->insert($status === UploadStatus::READY ? $ready : $staged->withStatus($status));

        if ($bytes !== null) {
            $this->storage->put($finalKey, $bytes, 'font/' . $extension);
        }

        return (int) $stored->id;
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
