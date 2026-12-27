<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Commands\GeneratePreviewDerivative;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Asset\Domain\ValueObjects\PreviewPolicy;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\Preview\Woff2SubsetToolchain;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FakePreviewDerivativeRepository;
use Tests\Support\Asset\FakeWoff2Toolchain;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * S3-M06 (work order §5; AST-S3-09): the WOFF2 preview derivative
 * pipeline — a DISTINCT derived asset stored under the derived/ root,
 * with parent linkage, checksum, size, MIME persisted; the master is
 * NEVER endangered by a preview failure (the work order's failure
 * matrix: "Preview generation failure -> Preview unavailable; master
 * remains safe"); the policy can disable binary previews; the toolchain
 * is a pinned seam (unconfigured -> preview-unavailable).
 *
 * @covers S3-M06
 */
final class PreviewDerivativeTest extends TestCase
{
    private const MASTER_KEY = 'private-master/0123456789abcdefghijkM.woff2';

    /** The toolchain's output material (byte-identical to the fake's). */
    private const WOFF2_BYTES = FakeWoff2Toolchain::MINIMAL_WOFF2;

    /** Real minimal WOFF2 as the MASTER material (the pipeline reads it read-only). */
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

        $this->baseDir = sys_get_temp_dir() . '/fontmarket-s3m06-' . bin2hex(random_bytes(4));

        $this->derivatives = new FakePreviewDerivativeRepository();
        $this->versions     = new FakeAssetVersionRepository();
        $this->storage      = new LocalFilesystemAdapter($this->baseDir);
        $this->audit        = new SpyAuditWriter();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The generated lane
    // ----------------------------------------------------------------

    public function testAGeneratedPreviewIsADistinctDerivedAsset(): void
    {
        $versionId = $this->stageReadyVersion();

        $derivative = $this->pipeline(new FakeWoff2Toolchain('valid'))->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::GENERATED, $derivative->status, 'A healthy toolchain generates the derivative.');
        self::assertSame('woff2-subset', $derivative->kind, 'The derivative kind vocabulary is persisted.');
        self::assertSame($versionId, $derivative->assetVersionId, 'The parent linkage is persisted.');

        // The derived key: under derived/, ends .woff2, differs from the master.
        self::assertNotNull($derivative->objectKey);
        self::assertStringStartsWith('derived/', $derivative->objectKey, 'The preview lands under the derived root.');
        self::assertStringEndsWith('.woff2', $derivative->objectKey);
        self::assertNotSame(self::MASTER_KEY, $derivative->objectKey, 'The preview key is NEVER the master key.');

        // The facts: checksum, size, MIME persisted.
        self::assertSame(hash('sha256', self::WOFF2_BYTES), $derivative->checksumSha256);
        self::assertSame(strlen(self::WOFF2_BYTES), $derivative->sizeBytes);
        self::assertSame('font/woff2', $derivative->contentType);

        // The object: stored bytes are byte-identical to the toolchain output.
        self::assertSame(self::WOFF2_BYTES, $this->storage->get($derivative->objectKey));

        // The master is untouched.
        self::assertSame(self::MASTER_BYTES, $this->storage->get(self::MASTER_KEY));

        self::assertContains('asset.preview_derivative', $this->audit->actions());
    }

    public function testGenerationIsIdempotentPerVersionAndKind(): void
    {
        $versionId = $this->stageReadyVersion();
        $pipeline  = $this->pipeline(new FakeWoff2Toolchain('valid'));

        $first  = $pipeline->handle($versionId);
        $second = $pipeline->handle($versionId);

        self::assertSame($first->id, $second->id, 'A second run returns the SAME row (unique per version+kind).');

        $derivedObjects = 0;

        foreach ($this->derivedObjects() as $key) {
            $derivedObjects++;
        }

        self::assertSame(1, $derivedObjects, 'No second derived object is minted.');
    }

    public function testAnUnavailableRowRecoversOnTheNextRun(): void
    {
        $versionId = $this->stageReadyVersion();

        // First run: the toolchain fails.
        $failed = $this->pipeline(new FakeWoff2Toolchain('fail'))->handle($versionId);
        self::assertSame(PreviewDerivativeStatus::UNAVAILABLE, $failed->status);
        self::assertStringContainsString('fake toolchain exploded', (string) $failed->reason);

        // Second run with a HEALTHY toolchain: the SAME row recovers to generated.
        $recovered = $this->pipeline(new FakeWoff2Toolchain('valid'))->handle($versionId);

        self::assertSame($failed->id, $recovered->id, 'The retry reuses the existing row.');
        self::assertSame(PreviewDerivativeStatus::GENERATED, $recovered->status);
        self::assertNotNull($recovered->objectKey);
        self::assertSame($this->storage->get($recovered->objectKey), self::WOFF2_BYTES);
    }

    // ----------------------------------------------------------------
    // The failure matrix (master remains safe)
    // ----------------------------------------------------------------

    public function testAToolchainFailureNeverTouchesTheMaster(): void
    {
        $versionId = $this->stageReadyVersion();

        $derivative = $this->pipeline(new FakeWoff2Toolchain('fail'))->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::UNAVAILABLE, $derivative->status);
        self::assertNull($derivative->objectKey, 'No object is written for a failed generation.');
        self::assertStringContainsString('toolchain', (string) $derivative->reason);

        self::assertSame([], $this->derivedObjects(), 'No derived object exists.');
        self::assertSame(self::MASTER_BYTES, $this->storage->get(self::MASTER_KEY), 'The master bytes are untouched.');
    }

    public function testAGarbageToolchainOutputFailsTheDeepGateClosed(): void
    {
        $versionId = $this->stageReadyVersion();

        $derivative = $this->pipeline(new FakeWoff2Toolchain('garbage'))->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::UNAVAILABLE, $derivative->status, 'A garbage output is never stored.');
        self::assertNull($derivative->objectKey);
        self::assertSame([], $this->derivedObjects());
        self::assertSame(self::MASTER_BYTES, $this->storage->get(self::MASTER_KEY));
    }

    public function testTheUnconfiguredDefaultToolchainReportsUnavailable(): void
    {
        $versionId = $this->stageReadyVersion();

        $derivative = $this->pipeline(new Woff2SubsetToolchain(null))->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::UNAVAILABLE, $derivative->status, 'No pinned toolchain binary -> preview unavailable.');
        self::assertStringContainsString('not configured', (string) $derivative->reason);
        self::assertNull($derivative->objectKey);
    }

    // ----------------------------------------------------------------
    // The policy lane
    // ----------------------------------------------------------------

    public function testThePolicyCanDisableBinaryPreviews(): void
    {
        $versionId = $this->stageReadyVersion();

        $derivative = $this->pipeline(new FakeWoff2Toolchain('valid'), new PreviewPolicy(false))->handle($versionId);

        self::assertSame(PreviewDerivativeStatus::DISABLED, $derivative->status, 'The disabled policy is recorded.');
        self::assertNull($derivative->objectKey, 'No preview object is written when disabled.');
        self::assertStringContainsString('disabled', (string) $derivative->reason);
        self::assertSame([], $this->derivedObjects());
        self::assertSame(self::MASTER_BYTES, $this->storage->get(self::MASTER_KEY), 'The master remains available to its own lanes.');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function pipeline(
        \Modules\Asset\Domain\Contracts\FontToolchainInterface $toolchain,
        ?PreviewPolicy $policy = null,
    ): GeneratePreviewDerivative {
        return new GeneratePreviewDerivative(
            $this->derivatives,
            $this->versions,
            $this->storage,
            $toolchain,
            $policy ?? new PreviewPolicy(true),
            new BasicAssetValidator(),
            $this->audit,
            new FixedClock(),
        );
    }

    /** Stage a READY version whose promoted object sits at the fixed master key. */
    private function stageReadyVersion(): int
    {
        $staged = AssetVersion::uploaded(
            1,
            1,
            ObjectKey::fromString('quarantine-staging/0123456789abcdefghijkS.woff2'),
            7,
            'local',
        );
        $ready = $staged->promoteKey(
            ObjectKey::fromString(self::MASTER_KEY),
            'font/otf',
            hash('sha256', self::MASTER_BYTES),
            strlen(self::MASTER_BYTES),
            null,
        );
        $this->storage->put($ready->objectKey->value, self::MASTER_BYTES, 'font/otf');
        $stored = $this->versions->insert($ready);

        return (int) $stored->id;
    }

    /** @return list<string> object keys under the derived/ root */
    private function derivedObjects(): array
    {
        $keys = [];
        $dir  = $this->baseDir . '/derived';

        if (! is_dir($dir)) {
            return [];
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $keys[] = 'derived/' . $entry;
            }
        }

        return $keys;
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
