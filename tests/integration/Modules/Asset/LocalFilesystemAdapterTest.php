<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use Modules\Asset\Domain\Enums\AssetVisibility;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;
use Tests\Support\TestCase;

/**
 * LocalFilesystemAdapter behavior (STR-001/STR-002/STR-007): put/get/copy/
 * delete round-trip under the four visibility roots, key-shape rejection
 * (no path traversal), and the no-presign dev posture.
 *
 * Integration lane: real filesystem under a per-test temp base dir.
 *
 * @covers STR-001 STR-002 STR-007
 */
final class LocalFilesystemAdapterTest extends TestCase
{
    private const OPAQUE = 'AbCdEfGhIjKlMnOpQrStUv';

    private const OPAQUE2 = 'ZyXwVuTsRqPoNmLkJiHgFe';

    private string $baseDir = '';

    private LocalFilesystemAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = sys_get_temp_dir() . '/fontmarket-asset-test-' . bin2hex(random_bytes(4));
        $this->adapter = new LocalFilesystemAdapter($this->baseDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    public function testCreatesTheFourVisibilityRoots(): void
    {
        foreach (['public', 'private-master', 'quarantine-staging', 'derived'] as $root) {
            self::assertDirectoryExists(
                $this->baseDir . '/' . $root,
                sprintf('Root %s must exist (PRD §6.8 pemisahan asset).', $root),
            );
        }
    }

    public function testPutGetRoundTripUnderEachRoot(): void
    {
        $cases = [
            'public'            => 'cover bytes',
            'private-master'    => 'paid master bytes',
            'quarantine-staging' => 'staged bytes',
            'derived'           => 'thumbnail bytes',
        ];

        foreach ($cases as $root => $bytes) {
            $key = sprintf('%s/%s.bin', $root, self::OPAQUE);

            $this->adapter->put($key, $bytes, 'application/octet-stream');

            self::assertTrue($this->adapter->exists($key));
            self::assertSame($bytes, $this->adapter->get($key));
        }
    }

    public function testGetReturnsNullForMissingObjects(): void
    {
        self::assertNull($this->adapter->get('private-master/' . self::OPAQUE . '.otf'));
        self::assertFalse($this->adapter->exists('private-master/' . self::OPAQUE . '.otf'));
    }

    public function testCopyLeavesTheSourceIntact(): void
    {
        $source = 'quarantine-staging/' . self::OPAQUE . '.otf';
        $target = 'private-master/' . self::OPAQUE2 . '.otf';

        $this->adapter->put($source, 'master bytes', 'font/otf');
        $this->adapter->copy($source, $target);

        self::assertSame('master bytes', $this->adapter->get($target));
        self::assertSame('master bytes', $this->adapter->get($source), 'Promotion copies — the quarantine source stays (STR-007 posture).');
    }

    public function testCopyMissingSourceThrows(): void
    {
        $this->expectException(StorageAdapterException::class);

        $this->adapter->copy('quarantine-staging/' . self::OPAQUE . '.otf', 'public/' . self::OPAQUE2 . '.png');
    }

    public function testDeleteRemovesTheObjectAndIsIdempotent(): void
    {
        $key = 'derived/' . self::OPAQUE . '.png';
        $this->adapter->put($key, 'thumb', 'image/png');

        $this->adapter->delete($key);
        $this->adapter->delete($key); // missing keys are OK

        self::assertFalse($this->adapter->exists($key));
    }

    public function testLocalReadablePathPointsAtTheRealFile(): void
    {
        $key = 'public/' . self::OPAQUE . '.png';
        $this->adapter->put($key, 'real bytes', 'image/png');

        $path = $this->adapter->localReadablePath($key);

        self::assertFileExists($path);
        self::assertSame('real bytes', (string) file_get_contents($path));
    }

    public function testLocalReadablePathThrowsForMissingObjects(): void
    {
        $this->expectException(StorageAdapterException::class);

        $this->adapter->localReadablePath('public/' . self::OPAQUE . '.png');
    }

    public function testPresignIsAlwaysNullInThisDevPosture(): void
    {
        // STR-008 posture: no presign capability -> the Delivery path is
        // proxied/app-mediated (limits stay enforceable at the app layer).
        self::assertNull($this->adapter->presign('private-master/' . self::OPAQUE . '.otf', 'GET', 300));
        self::assertNull($this->adapter->presign('quarantine-staging/' . self::OPAQUE . '.otf', 'PUT', 300));
    }

    public function testPathTraversalMaterialIsRejected(): void
    {
        $bad = [
            '../outside/' . self::OPAQUE . '.otf',
            'public/../private-master/' . self::OPAQUE . '.otf',
            '/absolute/' . self::OPAQUE . '.otf',
            'public\\' . self::OPAQUE . '.otf',
            'public/' . self::OPAQUE,
            'public/' . self::OPAQUE . '.otf.exe',
        ];

        foreach ($bad as $key) {
            try {
                $this->adapter->put($key, 'x', 'application/octet-stream');
                $rejected = false;
            } catch (StorageAdapterException) {
                $rejected = true;
            }

            self::assertTrue($rejected, sprintf('Key "%s" must be rejected before any filesystem touch.', $key));
        }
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
