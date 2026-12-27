<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Validation;

use Modules\Asset\Config\AssetRules;

/**
 * S3-M05 (work order §5; AST-S3-09 foundation): the safe package
 * processor — the DEEP content gate behind the magic-byte gate.
 *
 * Two scan cores over ONE reader abstraction (a positioned read
 * closure), so the bytes lane and the local-file lane share the SAME
 * verdict logic and violation wordings by construction (the S3-M03
 * drift-lock discipline):
 *   - archives: a pure-PHP ZIP central-directory scan (deliberately
 *     NOT ext-zip — the CI runner's extension set is frozen; zero
 *     composer changes). Every verdict is decided from DECLARED
 *     central-directory facts BEFORE any extraction — a zip bomb
 *     never inflates a single byte. Rejects: malformed structure
 *     (missing EOCD, out-of-bounds central directory, signature or
 *     count mismatch, multi-disk, zip64 markers), encrypted entries,
 *     unsafe entry names (traversal/absolute/drive/NUL), symlink or
 *     special-file Unix modes, unsupported compression methods,
 *     nested archives, per-entry compression-ratio bombs, aggregate
 *     uncompressed-size bombs, entry-count bombs.
 *   - fonts: table-directory structure parsing beyond the magic
 *     prefix — sfnt (numTables sane, directory and every record
 *     within the file, records after the directory, the mandatory
 *     'head' table present), WOFF/WOFF2 (header fields, directory
 *     bounds, 'head' entry, uncompressed-size ceilings). A spoofed
 *     body with a valid magic prefix no longer passes (T-S3-018).
 *
 * Bounded reads only: the EOCD tail scan reads at most 65,557 bytes;
 * every record read is positioned and count-bounded — the rest of
 * the material stays on disk (the S3-M03 streaming discipline).
 *
 * @covers S3-M05 (T-S3-015/016/017/018)
 */
final class SafePackageInspector
{
    private const EOCD_MIN_BYTES = 22;

    private const EOCD_TAIL_WINDOW = 65535;

    private const CENTRAL_ENTRY_FIXED_BYTES = 46;

    private const SFNT_HEADER_BYTES = 12;

    private const SFNT_RECORD_BYTES = 16;

    private const WOFF_HEADER_BYTES = 44;

    private const WOFF_RECORD_BYTES = 20;

    private const WOFF2_HEADER_BYTES = 48;

    private const WOFF2_RECORD_BYTES = 16;

    private const ZIP64_MARKER = 0xFFFFFFFF;

    /**
     * @param int $maxEntries             entry-count ceiling
     * @param int $maxUncompressedBytes  aggregate uncompressed-size ceiling
     * @param int $maxCompressionRatio   per-entry ratio ceiling (uncompressed:compressed)
     */
    public function __construct(
        private readonly int $maxEntries = AssetRules::MAX_ARCHIVE_ENTRIES,
        private readonly int $maxUncompressedBytes = AssetRules::MAX_ARCHIVE_UNCOMPRESSED_BYTES,
        private readonly int $maxCompressionRatio = AssetRules::MAX_ARCHIVE_COMPRESSION_RATIO,
    ) {
    }

    // ----------------------------------------------------------------
    // Public entry points (bytes lane + file lane per material kind)
    // ----------------------------------------------------------------

    /**
     * Deep-inspect ZIP material held in memory.
     *
     * @param string $bytes the staged bytes exactly as received
     *
     * @return list<string> violation wordings (empty = passes)
     */
    public function inspectArchiveString(string $bytes): array
    {
        return $this->scanArchive(
            static fn (int $offset, int $length): string => substr($bytes, $offset, $length),
            strlen($bytes),
        );
    }

    /**
     * Deep-inspect ZIP material on the local bounded materialization.
     *
     * @return list<string> violation wordings (empty = passes)
     */
    public function inspectArchiveFile(string $localPath): array
    {
        $handle = @fopen($localPath, 'rb');

        if ($handle === false) {
            return ['archive is malformed (the local material is unreadable)'];
        }

        try {
            return $this->scanArchive(
                self::fileReader($handle),
                (int) @filesize($localPath),
            );
        } finally {
            fclose($handle);
        }
    }

    /**
     * Deep-inspect font material held in memory (sfnt / WOFF / WOFF2 by extension).
     *
     * @return list<string> violation wordings (empty = passes)
     */
    public function inspectFontString(string $bytes, string $extension): array
    {
        return $this->scanFont(
            static fn (int $offset, int $length): string => substr($bytes, $offset, $length),
            strlen($bytes),
            $extension,
        );
    }

    /**
     * Deep-inspect font material on the local bounded materialization.
     *
     * @return list<string> violation wordings (empty = passes)
     */
    public function inspectFontFile(string $localPath, string $extension): array
    {
        $handle = @fopen($localPath, 'rb');

        if ($handle === false) {
            return ['font table directory is malformed (the local material is unreadable)'];
        }

        try {
            return $this->scanFont(
                self::fileReader($handle),
                (int) @filesize($localPath),
                $extension,
            );
        } finally {
            fclose($handle);
        }
    }

    // ----------------------------------------------------------------
    // The shared archive scan core
    // ----------------------------------------------------------------

    /**
     * @param \Closure(int, int): string $reader positioned read closure
     *
     * @return list<string>
     */
    private function scanArchive(\Closure $reader, int $length): array
    {
        if ($length < self::EOCD_MIN_BYTES) {
            return ['archive is malformed (end-of-central-directory record not found)'];
        }

        // Bounded tail scan for the EOCD record (the last occurrence wins).
        $tailLength = min($length, self::EOCD_MIN_BYTES + self::EOCD_TAIL_WINDOW);
        $tail       = $reader($length - $tailLength, $tailLength);
        $position   = strrpos($tail, "PK\x05\x06");

        if ($position === false || strlen($tail) - $position < self::EOCD_MIN_BYTES) {
            return ['archive is malformed (end-of-central-directory record not found)'];
        }

        $eocd = unpack(
            'vdisk/vcdDisk/ventriesThisDisk/vtotalEntries/VcdSize/VcdOffset',
            substr($tail, $position + 4, 18),
        );

        if ($eocd === false || $eocd['disk'] !== 0 || $eocd['cdDisk'] !== 0) {
            return ['archive is malformed (multi-disk archives are unsupported)'];
        }

        if ($eocd['totalEntries'] > $this->maxEntries) {
            return ['archive declares too many entries'];
        }

        if ($eocd['cdOffset'] + $eocd['cdSize'] > $length) {
            return ['archive is malformed (central directory out of file bounds)'];
        }

        $violations   = [];
        $offset       = $eocd['cdOffset'];
        $end          = $eocd['cdOffset'] + $eocd['cdSize'];
        $count        = 0;
        $totalUncompressed = 0;

        while ($offset < $end) {
            $header = $reader($offset, self::CENTRAL_ENTRY_FIXED_BYTES);

            if (strlen($header) < self::CENTRAL_ENTRY_FIXED_BYTES) {
                $violations[] = 'archive is malformed (truncated entry record)';

                break;
            }

            if (substr($header, 0, 4) !== "PK\x01\x02") {
                $violations[] = 'archive is malformed (entry signature mismatch)';

                break;
            }

            $entry = unpack(
                'vversionMade/vversionNeeded/vflags/vmethod/vmodTime/vmodDate'
                . '/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen'
                . '/vdiskStart/vinternalAttrs/VextAttrs/VlocalOffset',
                substr($header, 4),
            );

            $name = $reader($offset + self::CENTRAL_ENTRY_FIXED_BYTES, (int) $entry['nameLen']);

            if (strlen($name) < (int) $entry['nameLen']) {
                $violations[] = 'archive is malformed (truncated entry record)';

                break;
            }

            if (($entry['flags'] & 0x0001) !== 0) {
                $violations[] = sprintf('archive entry "%s" is encrypted (unsupported)', $name);
            }

            if ($entry['compSize'] === self::ZIP64_MARKER
                || $entry['uncompSize'] === self::ZIP64_MARKER
                || $entry['localOffset'] === self::ZIP64_MARKER
            ) {
                $violations[] = 'archive is malformed (zip64 archives are unsupported)';

                break;
            }

            if ($entry['method'] !== 0 && $entry['method'] !== 8) {
                $violations[] = sprintf('archive entry "%s" uses an unsupported compression method', $name);
            }

            if ($this->entryNameIsUnsafe($name)) {
                $violations[] = sprintf('archive entry "%s" declares an unsafe path (traversal, absolute, or device)', $name);
            }

            if ($this->entryModeIsSymlinkOrSpecial((int) $entry['extAttrs'])) {
                $violations[] = sprintf('archive entry "%s" declares a symlink or special file (unsupported)', $name);
            }

            if (str_ends_with(strtolower($name), '.zip')) {
                $violations[] = sprintf('archive entry "%s" is a nested archive (unsupported)', $name);
            }

            $compressed = max(1, (int) $entry['compSize']);

            if ((int) $entry['uncompSize'] > $compressed * $this->maxCompressionRatio) {
                $violations[] = sprintf('archive entry "%s" declares a compression ratio beyond the ceiling', $name);
            }

            $totalUncompressed += (int) $entry['uncompSize'];
            $count++;

            if ($count > $this->maxEntries) {
                $violations[] = 'archive declares too many entries';

                break;
            }

            $offset += self::CENTRAL_ENTRY_FIXED_BYTES + (int) $entry['nameLen'] + (int) $entry['extraLen'] + (int) $entry['commentLen'];
        }

        if ($count !== (int) $eocd['totalEntries']) {
            $violations[] = 'archive is malformed (entry count does not match the central directory)';
        }

        if ($totalUncompressed > $this->maxUncompressedBytes) {
            $violations[] = 'archive declares a total uncompressed size beyond the ceiling';
        }

        return $violations;
    }

    /**
     * An entry name is unsafe when it is empty, carries a NUL byte,
     * is absolute (leading '/' or '\'), names a drive (X:), or
     * climbs ('..' segment on either separator).
     */
    private function entryNameIsUnsafe(string $name): bool
    {
        if ($name === '' || str_contains($name, "\0")) {
            return true;
        }

        $normalized = str_replace('\\', '/', $name);

        if (str_starts_with($normalized, '/') || preg_match('#^[a-zA-Z]:#', $normalized) === 1) {
            return true;
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * The Unix mode lives in the upper half of the external attributes
     * (set by Unix creators). Symlinks and special files are refused;
     * regular files, directories, and DOS-only attributes pass.
     */
    private function entryModeIsSymlinkOrSpecial(int $extAttrs): bool
    {
        $type = ($extAttrs >> 16) & 0xF000;

        return in_array($type, [0xA000, 0xC000, 0x2000, 0x6000, 0x1000], true);
    }

    // ----------------------------------------------------------------
    // The shared font scan core
    // ----------------------------------------------------------------

    /**
     * @param \Closure(int, int): string $reader positioned read closure
     *
     * @return list<string>
     */
    private function scanFont(\Closure $reader, int $length, string $extension): array
    {
        return match ($extension) {
            'woff'  => $this->scanWoff($reader, $length),
            'woff2' => $this->scanWoff2($reader, $length),
            default => $this->scanSfnt($reader, $length),
        };
    }

    /** @return list<string> */
    private function scanSfnt(\Closure $reader, int $length): array
    {
        $header = $reader(0, self::SFNT_HEADER_BYTES);

        if (strlen($header) < self::SFNT_HEADER_BYTES) {
            return ['font table directory is malformed (truncated header)'];
        }

        $numTables = unpack('n', substr($header, 4, 2))[1];

        if ($numTables < 1) {
            return ['font table directory is malformed (numTables is zero)'];
        }

        $directoryEnd = self::SFNT_HEADER_BYTES + self::SFNT_RECORD_BYTES * $numTables;

        if ($directoryEnd > $length) {
            return ['font table directory is malformed (table directory extends beyond the file)'];
        }

        $violations = [];
        $hasHead    = false;

        for ($i = 0; $i < $numTables; $i++) {
            $record = $reader(self::SFNT_HEADER_BYTES + self::SFNT_RECORD_BYTES * $i, self::SFNT_RECORD_BYTES);

            if (strlen($record) < self::SFNT_RECORD_BYTES) {
                return ['font table directory is malformed (truncated table record)'];
            }

            $tag    = substr($record, 0, 4);
            $offset = unpack('N', substr($record, 8, 4))[1];
            $size   = unpack('N', substr($record, 12, 4))[1];

            if ($tag === 'head') {
                $hasHead = true;
            }

            if ($offset < $directoryEnd) {
                $violations[] = 'font table directory is malformed (table record overlaps the table directory)';
            }

            if ($offset + $size > $length) {
                $violations[] = 'font table directory is malformed (table record extends beyond the file)';
            }
        }

        if (! $hasHead) {
            $violations[] = 'font table directory is malformed (mandatory "head" table is missing)';
        }

        return $violations;
    }

    /** @return list<string> */
    private function scanWoff(\Closure $reader, int $length): array
    {
        $header = $reader(0, self::WOFF_HEADER_BYTES);

        if (strlen($header) < self::WOFF_HEADER_BYTES) {
            return ['font table directory is malformed (truncated header)'];
        }

        $declaredLength = unpack('N', substr($header, 8, 4))[1];
        $numTables      = unpack('n', substr($header, 12, 2))[1];
        $reserved       = unpack('n', substr($header, 14, 2))[1];

        if ($reserved !== 0) {
            return ['font table directory is malformed (reserved field is non-zero)'];
        }

        if ($declaredLength > $length) {
            return ['font table directory is malformed (declared length exceeds the file size)'];
        }

        if ($numTables < 1) {
            return ['font table directory is malformed (numTables is zero)'];
        }

        $directoryEnd = self::WOFF_HEADER_BYTES + self::WOFF_RECORD_BYTES * $numTables;

        if ($directoryEnd > $declaredLength) {
            return ['font table directory is malformed (table directory extends beyond the file)'];
        }

        $violations      = [];
        $hasHead         = false;
        $totalOriginal   = 0;

        for ($i = 0; $i < $numTables; $i++) {
            $record = $reader(self::WOFF_HEADER_BYTES + self::WOFF_RECORD_BYTES * $i, self::WOFF_RECORD_BYTES);

            if (strlen($record) < self::WOFF_RECORD_BYTES) {
                return ['font table directory is malformed (truncated table record)'];
            }

            $tag        = substr($record, 0, 4);
            $offset     = unpack('N', substr($record, 4, 4))[1];
            $compLength = unpack('N', substr($record, 8, 4))[1];
            $origLength = unpack('N', substr($record, 12, 4))[1];

            if ($tag === 'head') {
                $hasHead = true;
            }

            if ($offset + $compLength > $declaredLength) {
                $violations[] = 'font table directory is malformed (table record extends beyond the file)';
            }

            $totalOriginal += $origLength;
        }

        if ($totalOriginal > $this->maxUncompressedBytes) {
            $violations[] = 'font table directory is malformed (total uncompressed size beyond the ceiling)';
        }

        if (! $hasHead) {
            $violations[] = 'font table directory is malformed (mandatory "head" table is missing)';
        }

        return $violations;
    }

    /** @return list<string> */
    private function scanWoff2(\Closure $reader, int $length): array
    {
        $header = $reader(0, self::WOFF2_HEADER_BYTES);

        if (strlen($header) < self::WOFF2_HEADER_BYTES) {
            return ['font table directory is malformed (truncated header)'];
        }

        $declaredLength = unpack('N', substr($header, 8, 4))[1];
        $numTables      = unpack('n', substr($header, 16, 2))[1];
        $reserved       = unpack('n', substr($header, 18, 2))[1];
        $totalSfntSize  = unpack('N', substr($header, 20, 4))[1];

        if ($reserved !== 0) {
            return ['font table directory is malformed (reserved field is non-zero)'];
        }

        if ($declaredLength > $length) {
            return ['font table directory is malformed (declared length exceeds the file size)'];
        }

        if ($numTables < 1) {
            return ['font table directory is malformed (numTables is zero)'];
        }

        if ($totalSfntSize > $this->maxUncompressedBytes) {
            return ['font table directory is malformed (total uncompressed size beyond the ceiling)'];
        }

        $directoryEnd = self::WOFF2_HEADER_BYTES + self::WOFF2_RECORD_BYTES * $numTables;

        if ($directoryEnd > $declaredLength) {
            return ['font table directory is malformed (table directory extends beyond the file)'];
        }

        $violations = [];
        $hasHead    = false;

        for ($i = 0; $i < $numTables; $i++) {
            $record = $reader(self::WOFF2_HEADER_BYTES + self::WOFF2_RECORD_BYTES * $i, self::WOFF2_RECORD_BYTES);

            if (strlen($record) < self::WOFF2_RECORD_BYTES) {
                return ['font table directory is malformed (truncated table record)'];
            }

            if (substr($record, 0, 4) === 'head') {
                $hasHead = true;
            }
        }

        if (! $hasHead) {
            $violations[] = 'font table directory is malformed (mandatory "head" table is missing)';
        }

        return $violations;
    }

    /**
     * The positioned file reader over ONE shared handle (opened once,
     * closed by the caller's finally): short reads at EOF surface as
     * short strings — the scan cores treat them as truncation.
     *
     * @return \Closure(int, int): string
     */
    private static function fileReader($handle): \Closure
    {
        return static function (int $offset, int $length) use ($handle): string {
            if ($length <= 0) {
                return '';
            }

            fseek($handle, $offset);

            return (string) fread($handle, $length);
        };
    }
}
