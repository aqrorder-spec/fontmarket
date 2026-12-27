<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Domain\ValueObjects\FileValidationInput;
use Modules\Asset\Domain\ValueObjects\ValidationInput;
use Modules\Asset\Domain\ValueObjects\ValidationResult;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\Adapters\Validation\SafePackageInspector;
use Tests\Support\TestCase;

/**
 * S3-M05 (work order §5; AST-S3-09 foundation): the safe package
 * processor — the DEEP content gate behind the magic-byte gate.
 *
 * Pure-PHP central-directory archive scanning (no ext-zip — the CI
 * runner's extension set is frozen) and font table-directory parsing:
 * path traversal, absolute/drive paths, symlinks/special files,
 * encryption, zip bombs (ratio + aggregate + entry count), malformed
 * structures, nested archives, and spoofed font bodies are all
 * rejected BEFORE any extraction (zero inflation) on BOTH lanes
 * (bytes + local file — the drift-lock discipline).
 *
 * @covers S3-M05 (T-S3-015/016/017/018)
 */
final class SafePackageProcessorTest extends TestCase
{
    private const TABLE_DATA = 'HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX';

    /** Real minimal sfnt (version 0x00010000) - 12-byte header + 16-byte record + 52-byte table. */
    private const SFNT_BYTES =
        "\x00\x01\x00\x00"              // sfnt version 0x00010000
        . "\x00\x01"                     // numTables = 1
        . "\x00\x10"                     // searchRange
        . "\x00\x00"                     // entrySelector
        . "\x00\x00"                     // rangeShift
        . "head" . "\x00\x00\x00\x00"    // tag + checksum
        . "\x00\x00\x00\x1C"             // offset 28
        . "\x00\x00\x00\x34"             // length 52
        . self::TABLE_DATA;

    /** Real minimal CFF-outline OpenType (OTTO) - same directory shape. */
    private const OTTO_BYTES =
        "OTTO" . "\x00\x01"              // version + numTables = 1
        . "\x00\x10"                     // searchRange
        . "\x00\x00"                     // entrySelector
        . "\x00\x00"                     // rangeShift
        . "head" . "\x00\x00\x00\x00"    // tag + checksum
        . "\x00\x00\x00\x1C"             // offset 28
        . "\x00\x00\x00\x34"             // length 52
        . self::TABLE_DATA;

    /** Real minimal WOFF - 44-byte header + 20-byte directory + 52-byte table. */
    private const WOFF_BYTES =
        "wOFF" . "\x00\x01\x00\x00"      // signature + flavor
        . "\x00\x00\x00\x74"             // length = 116 (the whole file)
        . "\x00\x01"                     // numTables = 1
        . "\x00\x00"                     // reserved = 0
        . "\x00\x00\x00\x50"             // totalSfntSize = 80
        . "\x00\x01"                     // major version
        . "\x00\x00"                     // minor version
        . "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00" // meta*/priv* = 0
        . "head" . "\x00\x00\x00\x40"    // tag + offset 64
        . "\x00\x00\x00\x34"             // compLength 52
        . "\x00\x00\x00\x34"             // origLength 52
        . "\x00\x00\x00\x00"             // origChecksum 0
        . self::TABLE_DATA;

    /** Real minimal WOFF2 - 48-byte header + 16-byte directory. */
    private const WOFF2_BYTES =
        "wOF2" . "\x00\x01\x00\x00"      // signature + flavor
        . "\x00\x00\x00\x40"             // length = 64 (the whole file)
        . "\x00\x00\x00\x10"             // totalCompressedSize = 16
        . "\x00\x01"                     // numTables = 1
        . "\x00\x00"                     // reserved = 0
        . "\x00\x00\x00\x50"             // totalSfntSize = 80
        . "\x00\x01"                     // major version
        . "\x00\x00"                     // minor version
        . "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00" // meta*/priv* = 0
        . "head" . "\x00\x00\x00\x00"    // tag + origChecksum 0
        . "\x00\x00\x00\x34"             // origLength 52
        . "\x00\x00\x00\x34";            // transformLength 52

    /** Real minimal stored ZIP - local header + central directory + EOCD (readme.txt/"hello", stored). */
    private const ZIP_BYTES =
        "PK\x03\x04" . "\x0A\x00"          // signature + version needed
        . "\x00\x00"                        // flags
        . "\x00\x00"                        // method 0 (stored)
        . "\x00\x00"                        // mod time
        . "\x00\x00"                        // mod date
        . "\x86\xA6\x10\x36"                // crc32("hello")
        . "\x05\x00\x00\x00"                // compressed size 5
        . "\x05\x00\x00\x00"                // uncompressed size 5
        . "\x0A\x00"                        // name length 10
        . "\x00\x00"                        // extra length 0
        . "readme.txt" . "hello"
        . "PK\x01\x02" . "\x1E\x03"         // central signature + version made by
        . "\x0A\x00"                        // version needed
        . "\x00\x00"                        // flags
        . "\x00\x00"                        // method 0 (stored)
        . "\x00\x00"                        // mod time
        . "\x00\x00"                        // mod date
        . "\x86\xA6\x10\x36"                // crc32
        . "\x05\x00\x00\x00"                // compressed size 5
        . "\x05\x00\x00\x00"                // uncompressed size 5
        . "\x0A\x00"                        // name length 10
        . "\x00\x00"                        // extra length 0
        . "\x00\x00"                        // comment length 0
        . "\x00\x00"                        // disk number start
        . "\x00\x00"                        // internal attributes
        . "\x00\x00\xA4\x81"                // external attributes (unix mode 0100644 << 16)
        . "\x00\x00\x00\x00"                // local header offset 0
        . "readme.txt"
        . "PK\x05\x06" . "\x00\x00"         // EOCD signature + disk number
        . "\x00\x00"                        // central directory disk
        . "\x01\x00"                        // entries this disk
        . "\x01\x00"                        // total entries
        . "\x38\x00\x00\x00"                // central directory size 56
        . "\x2D\x00\x00\x00"                // central directory offset 45
        . "\x00\x00";                       // comment length 0


    private BasicAssetValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new BasicAssetValidator();
    }

    // ----------------------------------------------------------------
    // Positive lanes (T-S3-015..018's "valid supported fonts accepted")
    // ----------------------------------------------------------------

    public function testAValidStoredArchivePassesBothLanes(): void
    {
        [$bytesLane, $fileLane] = $this->deepLanes(self::ZIP_BYTES, 'zip');

        self::assertTrue($bytesLane->passed, 'A well-formed stored archive passes the deep gate.');
        self::assertTrue($fileLane->passed);
        self::assertSame('application/zip', $bytesLane->contentType);
    }

    public function testAValidArchiveWithDirectoryEntriesPassesBothLanes(): void
    {
        $archive = $this->zipBytes([
            ['name' => 'fonts/', 'content' => '', 'extAttrs' => 0x41ED0000],
            ['name' => 'fonts/master.otf', 'content' => 'x'],
        ]);

        [$bytesLane, $fileLane] = $this->deepLanes($archive, 'zip');

        self::assertTrue($bytesLane->passed, 'Directory entries are legitimate archive members.');
        self::assertTrue($fileLane->passed);
    }

    public function testValidFontsPassBothLanes(): void
    {
        $cases = [
            ['ttf', self::SFNT_BYTES],
            ['otf', self::SFNT_BYTES],
            ['otf', self::OTTO_BYTES],
            ['woff', self::WOFF_BYTES],
            ['woff2', self::WOFF2_BYTES],
        ];

        foreach ($cases as [$extension, $bytes]) {
            [$bytesLane, $fileLane] = $this->deepLanes($bytes, $extension);

            self::assertTrue($bytesLane->passed, "{$extension} minimal font passes the deep gate.");
            self::assertTrue($fileLane->passed);
        }
    }

    // ----------------------------------------------------------------
    // Unsafe entry names (T-S3-015)
    // ----------------------------------------------------------------

    public function testTraversalEntryNamesAreRejected(): void
    {
        $names = [
            '../escape.txt',
            'fonts/../../escape.txt',
            "..\\..\\escape.txt",
            'fonts/..\\escape.txt',
            '..',
        ];

        foreach ($names as $name) {
            $archive = $this->zipBytes([['name' => $name, 'content' => 'x']]);

            [$bytesLane] = $this->deepLanes($archive, 'zip');

            self::assertFalse($bytesLane->passed, "The traversal name \"{$name}\" must be rejected.");
            self::assertStringContainsString('unsafe path', implode(' ', $bytesLane->violations));
        }
    }

    public function testAbsoluteAndDriveLetterNamesAreRejected(): void
    {
        $names = ['/etc/passwd', "\\windows\\system32\\evil.dll", 'C:\\evil.txt', 'c:/evil.txt'];

        foreach ($names as $name) {
            $archive = $this->zipBytes([['name' => $name, 'content' => 'x']]);

            [$bytesLane] = $this->deepLanes($archive, 'zip');

            self::assertFalse($bytesLane->passed, "The absolute/device name \"{$name}\" must be rejected.");
            self::assertStringContainsString('unsafe path', implode(' ', $bytesLane->violations));
        }
    }

    public function testEmptyEntryNamesAreRejected(): void
    {
        $archive = $this->zipBytes([['name' => '', 'content' => 'x']]);

        [$bytesLane] = $this->deepLanes($archive, 'zip');

        self::assertFalse($bytesLane->passed);
        self::assertStringContainsString('unsafe path', implode(' ', $bytesLane->violations));
    }

    // ----------------------------------------------------------------
    // Symlinks / special files (T-S3-017)
    // ----------------------------------------------------------------

    public function testSymlinkAndSpecialFileEntriesAreRejected(): void
    {
        $attrs = [
            'symlink'  => 0xA1FF0000,
            'socket'   => 0xC1FF0000,
            'chardev'  => 0x21A40000,
            'blockdev' => 0x61A40000,
            'fifo'     => 0x11A40000,
        ];

        foreach ($attrs as $label => $extAttrs) {
            $archive = $this->zipBytes([['name' => 'entry.bin', 'content' => 'x', 'extAttrs' => $extAttrs]]);

            [$bytesLane] = $this->deepLanes($archive, 'zip');

            self::assertFalse($bytesLane->passed, "A {$label} entry must be rejected.");
            self::assertStringContainsString('symlink or special file', implode(' ', $bytesLane->violations));
        }
    }

    // ----------------------------------------------------------------
    // Encryption / methods / nesting (T-S3-015 family)
    // ----------------------------------------------------------------

    public function testEncryptedEntriesAreRejected(): void
    {
        $archive = $this->zipBytes([['name' => 'secret.txt', 'content' => 'x', 'flags' => 0x0001]]);

        [$bytesLane] = $this->deepLanes($archive, 'zip');

        self::assertFalse($bytesLane->passed);
        self::assertStringContainsString('encrypted', implode(' ', $bytesLane->violations));
    }

    public function testUnsupportedCompressionMethodsAreRejected(): void
    {
        foreach ([12, 14, 93] as $method) {
            $archive = $this->zipBytes([['name' => 'entry.bin', 'content' => 'x', 'method' => $method]]);

            [$bytesLane] = $this->deepLanes($archive, 'zip');

            self::assertFalse($bytesLane->passed, "Method {$method} must be rejected (fail closed).");
            self::assertStringContainsString('unsupported compression method', implode(' ', $bytesLane->violations));
        }
    }

    public function testNestedArchiveEntriesAreRejected(): void
    {
        foreach (['inner.zip', 'INNER.ZIP', 'fonts/inner.Zip'] as $name) {
            $archive = $this->zipBytes([['name' => $name, 'content' => "PK\x03\x04junk"]]);

            [$bytesLane] = $this->deepLanes($archive, 'zip');

            self::assertFalse($bytesLane->passed, "The nested archive \"{$name}\" must be rejected.");
            self::assertStringContainsString('nested archive', implode(' ', $bytesLane->violations));
        }
    }

    // ----------------------------------------------------------------
    // Zip bombs (T-S3-016)
    // ----------------------------------------------------------------

    public function testCompressionRatioBombsAreRejected(): void
    {
        // Declared 1 compressed byte inflating to 100000 — ratio 100000:1.
        $archive = $this->zipBytes([['name' => 'bomb.bin', 'content' => 'x', 'compSize' => 1, 'uncompSize' => 100000]]);

        [$bytesLane, $fileLane] = $this->deepLanes($archive, 'zip');

        self::assertFalse($bytesLane->passed, 'A 100000:1 ratio entry is a bomb and must be rejected.');
        self::assertFalse($fileLane->passed);
        self::assertStringContainsString('compression ratio beyond the ceiling', implode(' ', $bytesLane->violations));
    }

    public function testAggregateUncompressedBombsAreRejected(): void
    {
        // Two entries each declaring 600 MB uncompressed — 1.2 GB aggregate.
        $archive = $this->zipBytes([
            ['name' => 'a.bin', 'content' => 'x', 'compSize' => 1, 'uncompSize' => 600000000],
            ['name' => 'b.bin', 'content' => 'x', 'compSize' => 1, 'uncompSize' => 600000000],
        ]);

        [$bytesLane] = $this->deepLanes($archive, 'zip');

        self::assertFalse($bytesLane->passed, 'A 1.2 GB aggregate is a bomb and must be rejected.');
        self::assertStringContainsString('total uncompressed size beyond the ceiling', implode(' ', $bytesLane->violations));
    }

    public function testEntryCountCeilingIsEnforced(): void
    {
        $entries = [];

        for ($i = 0; $i < 1025; $i++) {
            $entries[] = ['name' => "e{$i}", 'content' => ''];
        }

        $archive = $this->zipBytes($entries);

        [$bytesLane] = $this->deepLanes($archive, 'zip');

        self::assertFalse($bytesLane->passed, '1025 declared entries exceed the 1024-entry ceiling.');
        self::assertStringContainsString('too many entries', implode(' ', $bytesLane->violations));
    }

    public function testTightInjectedLimitsRejectSmallBombs(): void
    {
        $tight = new BasicAssetValidator(
            inspector: new SafePackageInspector(maxEntries: 1, maxUncompressedBytes: 10, maxCompressionRatio: 5),
        );

        $countBomb = $this->zipBytes([
            ['name' => 'a.bin', 'content' => 'x'],
            ['name' => 'b.bin', 'content' => 'x'],
        ]);
        $result = $tight->validateContent(new ValidationInput($countBomb, null, null, null, 'zip'));
        self::assertFalse($result->passed, 'Two entries against a 1-entry ceiling must fail.');
        self::assertStringContainsString('too many entries', implode(' ', $result->violations));

        $totalBomb = $this->zipBytes([['name' => 'a.bin', 'content' => 'x', 'uncompSize' => 11]]);
        $result = $tight->validateContent(new ValidationInput($totalBomb, null, null, null, 'zip'));
        self::assertFalse($result->passed, '11 declared bytes against a 10-byte ceiling must fail.');
        self::assertStringContainsString('total uncompressed size beyond the ceiling', implode(' ', $result->violations));

        $ratioBomb = $this->zipBytes([['name' => 'a.bin', 'content' => 'x', 'compSize' => 1, 'uncompSize' => 6]]);
        $result = $tight->validateContent(new ValidationInput($ratioBomb, null, null, null, 'zip'));
        self::assertFalse($result->passed, 'A 6:1 ratio against a 5:1 ceiling must fail.');
        self::assertStringContainsString('compression ratio beyond the ceiling', implode(' ', $result->violations));
    }

    // ----------------------------------------------------------------
    // Malformed archives
    // ----------------------------------------------------------------

    public function testMalformedArchivesAreRejected(): void
    {
        $cases = [
            'no EOCD'        => $this->zipBytes([['name' => 'a.bin', 'content' => 'x']], ['omitEocd' => true]),
            'CD signature'   => $this->zipBytes([['name' => 'a.bin', 'content' => 'x']], ['cdSignature' => "\x00\x00\x00\x00"]),
            'count mismatch' => $this->zipBytes([['name' => 'a.bin', 'content' => 'x']], ['eocdTotalEntries' => 2]),
            'CD out of bounds' => $this->zipBytes([['name' => 'a.bin', 'content' => 'x']], ['cdOffset' => 4096]),
            'multi-disk'     => $this->zipBytes([['name' => 'a.bin', 'content' => 'x']], ['eocdDisk' => 1]),
            'zip64 marker'   => $this->zipBytes([['name' => 'a.bin', 'content' => 'x', 'uncompSize' => 0xFFFFFFFF]]),
        ];

        foreach ($cases as $label => $archive) {
            [$bytesLane] = $this->deepLanes($archive, 'zip');

            self::assertFalse($bytesLane->passed, "A malformed archive ({$label}) must be rejected.");
            self::assertStringContainsString('archive is malformed', implode(' ', $bytesLane->violations));
        }
    }

    // ----------------------------------------------------------------
    // Font structure validation (T-S3-018: content beyond magic)
    // ----------------------------------------------------------------

    public function testSpoofedFontBodiesAreRejectedBeyondTheMagicGate(): void
    {
        // Magic matches (0x00010000) but the body is garbage: numTables
        // = 0x6761 (26465) — the table directory extends far beyond EOF.
        $spoofed = "\x00\x01\x00\x00ga-not-a-table-directory-payload";

        [$bytesLane, $fileLane] = $this->deepLanes($spoofed, 'ttf');

        self::assertFalse($bytesLane->passed, 'A magic-matched garbage body must be rejected (T-S3-018).');
        self::assertFalse($fileLane->passed);
        self::assertStringContainsString('font table directory is malformed', implode(' ', $bytesLane->violations));
    }

    public function testFontDirectoryMalformationsAreRejected(): void
    {
        $numTablesZero   = "\x00\x01\x00\x00\x00\x00\x00\x10\x00\x00\x00\x00";
        $recordPastEof   = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
            . "head\x00\x00\x00\x00\x00\x00\xFF\xFF\x00\x00\x00\x34";
        $missingHead     = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
            . "cmap\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x00\x34" . self::TABLE_DATA;
        $recordOverlapsDirectory = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00"
            . "head\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x34" . self::TABLE_DATA;
        $truncatedHeader = "wOFF\x00";

        $cases = [
            'numTables zero'                => ['ttf', $numTablesZero],
            'record past EOF'               => ['ttf', $recordPastEof],
            'missing head table'            => ['otf', $missingHead],
            'record overlaps the directory' => ['ttf', $recordOverlapsDirectory],
            'truncated header'              => ['woff', $truncatedHeader],
        ];

        foreach ($cases as $label => [$extension, $bytes]) {
            [$bytesLane] = $this->deepLanes($bytes, $extension);

            self::assertFalse($bytesLane->passed, "A malformed font structure ({$label}) must be rejected.");
            self::assertStringContainsString('font table directory is malformed', implode(' ', $bytesLane->violations));
        }
    }

    public function testWoffHeaderViolationsAreRejected(): void
    {
        $reservedNonZero = "wOFF\x00\x01\x00\x00\x00\x00\x00\x74\x00\x01\x00\x01\x00\x00\x00\x50"
            . "\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            . "head\x00\x00\x00\x40\x00\x00\x00\x34\x00\x00\x00\x34\x00\x00\x00\x00" . self::TABLE_DATA;
        $lengthPastEof   = "wOFF\x00\x01\x00\x00\x00\x00\xFF\xFF\x00\x01\x00\x00\x00\x00\x00\x50"
            . "\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            . "head\x00\x00\x00\x40\x00\x00\x00\x34\x00\x00\x00\x34\x00\x00\x00\x00" . self::TABLE_DATA;
        $missingHead     = "wOFF\x00\x01\x00\x00\x00\x00\x00\x74\x00\x01\x00\x00\x00\x00\x00\x50"
            . "\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            . "cmap\x00\x00\x00\x40\x00\x00\x00\x34\x00\x00\x00\x34\x00\x00\x00\x00" . self::TABLE_DATA;

        foreach (['reserved non-zero' => $reservedNonZero, 'length past EOF' => $lengthPastEof, 'missing head entry' => $missingHead] as $label => $bytes) {
            [$bytesLane] = $this->deepLanes($bytes, 'woff');

            self::assertFalse($bytesLane->passed, "A malformed WOFF header ({$label}) must be rejected.");
            self::assertStringContainsString('font table directory is malformed', implode(' ', $bytesLane->violations));
        }
    }

    public function testWoff2HeaderViolationsAreRejected(): void
    {
        $reservedNonZero = "wOF2\x00\x01\x00\x00\x00\x00\x00\x40\x00\x00\x00\x10\x00\x01\x00\x01"
            . "\x00\x00\x00\x50\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            . "\x00\x00\x00\x00\x00\x00\x00\x00"
            . "head\x00\x00\x00\x00\x00\x00\x00\x34\x00\x00\x00\x34";
        $sfntSizeBomb    = "wOF2\x00\x01\x00\x00\x00\x00\x00\x40\x00\x00\x00\x10\x00\x01\x00\x00"
            . "\x7F\xFF\xFF\xFF\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            . "\x00\x00\x00\x00\x00\x00\x00\x00"
            . "head\x00\x00\x00\x00\x00\x00\x00\x34\x00\x00\x00\x34";

        $cases = ['reserved non-zero' => $reservedNonZero, 'totalSfntSize bomb' => $sfntSizeBomb];

        foreach ($cases as $label => $bytes) {
            [$bytesLane] = $this->deepLanes($bytes, 'woff2');

            self::assertFalse($bytesLane->passed, "A malformed WOFF2 header ({$label}) must be rejected.");
            self::assertStringContainsString('font table directory is malformed', implode(' ', $bytesLane->violations));
        }
    }

    // ----------------------------------------------------------------
    // Determinism + drift-lock
    // ----------------------------------------------------------------

    public function testTheDeepScanIsDeterministic(): void
    {
        $archive = $this->zipBytes([['name' => '../escape.txt', 'content' => 'x']]);

        $first  = $this->validator->validateContent(new ValidationInput($archive, null, null, null, 'zip'));
        $second = $this->validator->validateContent(new ValidationInput($archive, null, null, null, 'zip'));

        self::assertSame($first->violations, $second->violations, 'The deep scan is deterministic.');
    }

    public function testTheBytesAndFileLanesAgreeOnEveryDeepVerdict(): void
    {
        $materials = [
            ['zip', self::ZIP_BYTES],
            ['zip', $this->zipBytes([['name' => '../escape.txt', 'content' => 'x']])],
            ['zip', $this->zipBytes([['name' => 'link.bin', 'content' => 'x', 'extAttrs' => 0xA1FF0000]])],
            ['ttf', self::SFNT_BYTES],
            ['ttf', "\x00\x01\x00\x00garbage-not-a-directory-at-all"],
            ['woff', self::WOFF_BYTES],
            ['woff2', self::WOFF2_BYTES],
        ];

        foreach ($materials as [$extension, $bytes]) {
            $path = $this->materialize($bytes);

            $bytesLane = $this->validator->validateContent(new ValidationInput($bytes, null, null, null, $extension));
            $fileLane  = $this->validator->validateContentFile(new FileValidationInput($path, null, null, null, $extension));

            self::assertSame($bytesLane->passed, $fileLane->passed, "pass drift for {$extension}");
            self::assertSame($bytesLane->violations, $fileLane->violations, "violation drift for {$extension}");
            self::assertSame($bytesLane->contentType, $fileLane->contentType, "content type drift for {$extension}");
            self::assertSame($bytesLane->sizeBytes, $fileLane->sizeBytes, "size drift for {$extension}");

            unlink($path);
        }
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    /**
     * Pure-PHP stored ZIP builder (S3-M05 test material — no ext-zip):
     * local header + central directory + EOCD, with entry-level and
     * EOCD-level knobs for the attack fixtures.
     *
     * @param list<array{name: string, content?: string, flags?: int, method?: int, extAttrs?: int, compSize?: int, uncompSize?: int}> $entries
     * @param array<string, mixed> $overrides omitEocd|cdSignature|eocdTotalEntries|cdOffset|eocdDisk
     */
    private function zipBytes(array $entries, array $overrides = []): string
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
            $crc     = crc32($content);

            $records[] = [
                'name'   => $name,
                'flags'  => $flags,
                'method' => $method,
                'crc'    => $crc,
                'comp'   => $comp,
                'uncomp' => $uncomp,
                'attrs'  => $entry['extAttrs'] ?? 0x81A40000,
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
            $cd .= ($overrides['cdSignature'] ?? "PK\x01\x02")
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

        if ($overrides['omitEocd'] ?? false) {
            return $out;
        }

        return $out . "PK\x05\x06"
            . pack('v', $overrides['eocdDisk'] ?? 0) . pack('v', 0)
            . pack('v', count($entries)) . pack('v', $overrides['eocdTotalEntries'] ?? count($entries))
            . pack('V', strlen($cd)) . pack('V', $overrides['cdOffset'] ?? $cdStart)
            . pack('v', 0);
    }

    /**
     * Run BOTH deep lanes (bytes + local file) over the same material
     * and additionally assert they agree — the drift-lock helper.
     *
     * @return array{0: ValidationResult, 1: ValidationResult}
     */
    private function deepLanes(string $bytes, string $extension): array
    {
        $path = $this->materialize($bytes);

        $bytesLane = $this->validator->validateContent(new ValidationInput($bytes, null, null, null, $extension));
        $fileLane  = $this->validator->validateContentFile(new FileValidationInput($path, null, null, null, $extension));

        self::assertSame($bytesLane->passed, $fileLane->passed, 'Deep verdict drift (pass) for extension ' . $extension);
        self::assertSame($bytesLane->violations, $fileLane->violations, 'Deep verdict drift (violations) for extension ' . $extension);

        unlink($path);

        return [$bytesLane, $fileLane];
    }

    private function materialize(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fm-s3m05-');

        file_put_contents($path, $bytes);

        return $path;
    }
}
