<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Domain\Exceptions\UnsafePackageException;
use Modules\Asset\Infrastructure\Adapters\Validation\SafePackageExtractor;
use Tests\Support\TestCase;

/**
 * S3-M13-B (re-audit work order §6.2): the SAFE ZIP extraction — the
 * separate extractor abstraction (never a merged inspector/extractor):
 * the full rejection battery (zip slip, absolute paths, symlink
 * entries, nested archives, entry-count/expanded-size/ratio bombs,
 * duplicate normalized paths), extension-allowlisted extraction with
 * content/magic verification, CRC corruption refusal, the workspace
 * that is ALWAYS removed, and the pre-existing-symlink fail-closed
 * lane.
 *
 * @covers S3-M13 (the extraction half)
 */
final class SafePackageExtractionTest extends TestCase
{
    private const SFNT_BYTES =
        "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
        . "head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x00\x34"
        . "HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX";

    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = sys_get_temp_dir() . '/fontmarket-s3m13b-' . bin2hex(random_bytes(4));
        mkdir($this->baseDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The rejection battery
    // ----------------------------------------------------------------

    public function testRejectsZipSlipTraversal(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'ok.ttf', 'content' => self::SFNT_BYTES],
            ['name' => '../evil.ttf', 'content' => self::SFNT_BYTES],
        ]));

        try {
            $this->extractor()->extractFontFiles($path, static fn (): null => null);
            self::fail('A traversal entry must reject the whole archive.');
        } catch (UnsafePackageException $failure) {
            self::assertStringContainsString('unsafe path', $failure->getMessage());
        }

        self::assertFileDoesNotExist($this->baseDir . '/evil.ttf', 'No file escaped the workspace.');
    }

    public function testRejectsAbsolutePaths(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => '/tmp/evil.ttf', 'content' => self::SFNT_BYTES],
        ]));

        $this->assertRejected($path, 'unsafe path');
    }

    public function testRejectsSymlinkEntries(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'link.ttf', 'content' => self::SFNT_BYTES, 'extAttrs' => 0xA1FF0000],
        ]));

        $this->assertRejected($path, 'symlink');
    }

    public function testRejectsNestedArchiveByPolicy(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'inner.zip', 'content' => 'PK\x03\x04whatever'],
        ]));

        $this->assertRejected($path, 'nested archive');
    }

    public function testRejectsTooManyEntries(): void
    {
        $entries = [];

        for ($i = 0; $i < 5; $i++) {
            $entries[] = ['name' => 'font' . $i . '.ttf', 'content' => self::SFNT_BYTES];
        }

        $path = $this->materialize($this->zipBytes($entries));

        $this->assertRejected($path, 'too many entries', maxEntries: 4);
    }

    public function testRejectsExpandedSizeLimit(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'bomb.ttf', 'content' => str_repeat('A', 512)],
        ]));

        $this->assertRejected($path, 'uncompressed size', maxUncompressedBytes: 256);
    }

    public function testRejectsCompressionRatioBomb(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'ratio.ttf', 'content' => str_repeat('A', 5000), 'compSize' => 10],
        ]));

        $this->assertRejected($path, 'compression ratio');
    }

    public function testRejectsDuplicateNormalizedPaths(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'font.ttf', 'content' => self::SFNT_BYTES],
            ['name' => './font.ttf', 'content' => self::SFNT_BYTES],
        ]));

        $this->assertRejected($path, 'duplicate');
    }

    public function testRejectsCrcCorruption(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'corrupt.ttf', 'content' => self::SFNT_BYTES, 'crc' => 0xDEADBEEF],
        ]));

        $this->assertRejected($path, 'checksum');
    }

    public function testRejectsMagicMismatchOnAllowedExtension(): void
    {
        // The extension says font; the content is not a font: extension
        // alone is never trusted.
        $path = $this->materialize($this->zipBytes([
            ['name' => 'spoof.ttf', 'content' => 'this is not a font at all'],
        ]));

        $this->assertRejected($path, 'magic');
    }

    public function testFailsClosedOnPreexistingSymlinkWorkspace(): void
    {
        $symlinkedBase = $this->baseDir . '/symlinked-base';
        $realBase      = $this->baseDir . '/real-base';
        mkdir($realBase, 0775, true);
        symlink($realBase, $symlinkedBase);

        $path = $this->materialize($this->zipBytes([
            ['name' => 'font.ttf', 'content' => self::SFNT_BYTES],
        ]));

        try {
            $this->extractor(workspaceBaseDir: $symlinkedBase)->extractFontFiles($path, static fn (): null => null);
            self::fail('A symlinked workspace base must fail closed.');
        } catch (UnsafePackageException $failure) {
            self::assertStringContainsString('symlink', $failure->getMessage());
        }
    }

    // ----------------------------------------------------------------
    // The extraction lanes
    // ----------------------------------------------------------------

    public function testExtractsOnlyAllowedFontFiles(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'the-font.ttf', 'content' => self::SFNT_BYTES],
            ['name' => 'readme.txt', 'content' => 'docs'],
            ['name' => 'cover.png', 'content' => 'fakepng'],
            ['name' => 'run.sh', 'content' => '#!/bin/sh'],
            ['name' => 'license.pdf', 'content' => 'pdfbytes'],
        ]));

        $seen = [];
        $names = [];

        $this->extractor()->extractFontFiles($path, function (array $files) use (&$seen, &$names): void {
            foreach ($files as $file) {
                $names[] = $file->originalName;
                $seen[$file->originalName] = file_get_contents($file->workspacePath);
            }
        });

        self::assertSame(['the-font.ttf'], $names, 'ONLY the allowlisted font file is extracted.');
        self::assertSame(self::SFNT_BYTES, $seen['the-font.ttf'], 'The extracted bytes round-trip exactly.');
    }

    public function testExtractsDeflateEntries(): void
    {
        $compressed = gzdeflate(self::SFNT_BYTES);

        $path = $this->materialize($this->zipBytes([
            // The ZIP spec: the CRC-32 covers the UNCOMPRESSED data.
            ['name' => 'deflated.ttf', 'content' => $compressed, 'method' => 8, 'uncompSize' => strlen(self::SFNT_BYTES), 'crc' => crc32(self::SFNT_BYTES)],
        ]));

        $seen = null;

        $this->extractor()->extractFontFiles($path, function (array $files) use (&$seen): void {
            $seen = file_get_contents($files[0]->workspacePath);
        });

        self::assertSame(self::SFNT_BYTES, $seen, 'A deflate entry inflates to the exact original bytes.');
    }

    public function testTheWorkspaceIsAlwaysRemovedOnSuccess(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'font.ttf', 'content' => self::SFNT_BYTES],
        ]));

        $workspaceSeen = null;

        $this->extractor()->extractFontFiles($path, function (array $files) use (&$workspaceSeen): void {
            $workspaceSeen = dirname($files[0]->workspacePath);
            self::assertDirectoryExists($workspaceSeen, 'The workspace exists while the consumer runs.');
        });

        self::assertDirectoryDoesNotExist($workspaceSeen, 'The workspace is removed after a successful consumer run.');
    }

    public function testTheWorkspaceIsAlwaysRemovedWhenTheConsumerFails(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'font.ttf', 'content' => self::SFNT_BYTES],
        ]));

        $workspaceSeen = null;

        try {
            $this->extractor()->extractFontFiles($path, function (array $files) use (&$workspaceSeen): void {
                $workspaceSeen = dirname($files[0]->workspacePath);
                throw new \RuntimeException('the consumer failed mid-flight');
            });
            self::fail('The consumer failure must propagate.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('consumer failed', $failure->getMessage());
        }

        self::assertDirectoryDoesNotExist($workspaceSeen, 'The workspace is removed even when the consumer fails.');
    }

    public function testTheSelectionOrderIsDeterministic(): void
    {
        $path = $this->materialize($this->zipBytes([
            ['name' => 'zeta.ttf', 'content' => self::SFNT_BYTES],
            ['name' => 'alpha.ttf', 'content' => self::SFNT_BYTES],
            ['name' => 'mid.ttf', 'content' => self::SFNT_BYTES],
        ]));

        $names = [];

        $this->extractor()->extractFontFiles($path, function (array $files) use (&$names): void {
            foreach ($files as $file) {
                $names[] = $file->originalName;
            }
        });

        self::assertSame(['alpha.ttf', 'mid.ttf', 'zeta.ttf'], $names, 'The selection order is deterministic (name-sorted).');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function extractor(
        int $maxEntries = 1024,
        int $maxUncompressedBytes = 1073741824,
        int $maxCompressionRatio = 100,
        ?string $workspaceBaseDir = null,
    ): SafePackageExtractor {
        return new SafePackageExtractor(
            $maxEntries,
            $maxUncompressedBytes,
            $maxCompressionRatio,
            $workspaceBaseDir ?? $this->baseDir,
        );
    }

    private function assertRejected(string $path, string $needle, int $maxEntries = 1024, int $maxUncompressedBytes = 1073741824): void
    {
        try {
            $this->extractor($maxEntries, $maxUncompressedBytes)->extractFontFiles($path, static fn (): null => null);
            self::fail('The unsafe archive must be rejected (' . $needle . ').');
        } catch (UnsafePackageException $failure) {
            self::assertStringContainsString($needle, $failure->getMessage());
        }
    }

    private function materialize(string $bytes): string
    {
        $path = tempnam($this->baseDir, 'fm-s3m13b-archive-');

        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * Pure-PHP stored/deflate ZIP builder (the S3-M05 test material,
     * extended with the crc knob) — no ext-zip.
     *
     * @param list<array{name: string, content?: string, flags?: int, method?: int, extAttrs?: int, compSize?: int, uncompSize?: int, crc?: int}> $entries
     */
    private function zipBytes(array $entries): string
    {
        $out     = '';
        $records = [];

        foreach ($entries as $entry) {
            $name    = $entry['name'];
            $content = $entry['content'] ?? '';
            $flags   = $entry['flags'] ?? 0;
            $method  = $entry['method'] ?? 0;
            $comp    = $entry['compSize'] ?? strlen($content);
            $uncomp  = $entry['uncompSize'] ?? strlen($content);
            $crc     = $entry['crc'] ?? crc32($content);

            $records[] = [
                'name' => $name, 'flags' => $flags, 'method' => $method,
                'crc' => $crc, 'comp' => $comp, 'uncomp' => $uncomp,
                'attrs' => $entry['extAttrs'] ?? 0x81A40000,
                'offset' => strlen($out),
            ];

            $out .= "PK\x03\x04"
                . pack('v', 0x0A) . pack('v', $flags) . pack('v', $method)
                . "\x00\x00\x00\x00"
                . pack('V', $crc) . pack('V', $comp) . pack('V', $uncomp)
                . pack('v', strlen($name)) . pack('v', 0)
                . $name . $content;
        }

        $cdStart = strlen($out);
        $cd = '';

        foreach ($records as $record) {
            $cd .= "PK\x01\x02"
                . pack('v', 0x031E) . pack('v', 0x0A)
                . pack('v', $record['flags']) . pack('v', $record['method'])
                . "\x00\x00\x00\x00"
                . pack('V', $record['crc']) . pack('V', $record['comp']) . pack('V', $record['uncomp'])
                . pack('v', strlen($record['name'])) . pack('v', 0) . pack('v', 0)
                . pack('v', 0) . pack('v', 0)
                . pack('V', $record['attrs']) . pack('V', $record['offset'])
                . $record['name'];
        }

        $out .= $cd;

        return $out . "PK\x05\x06"
            . pack('v', 0) . pack('v', 0)
            . pack('v', count($entries)) . pack('v', count($entries))
            . pack('V', strlen($cd)) . pack('V', $cdStart)
            . pack('v', 0);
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
