<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Validation;

use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\SafePackageExtractorInterface;
use Modules\Asset\Domain\Entities\ExtractedFontFile;
use Modules\Asset\Domain\Exceptions\UnsafePackageException;

/**
 * S3-M13-B (the re-audit work order §6.2): the SAFE package extractor —
 * a SEPARATE abstraction from the M05 SafePackageInspector (validation
 * and extraction stay independently testable surfaces; never merged).
 *
 * Pure-PHP (deliberately NOT ext-zip — the frozen CI extension rule):
 * the central directory is parsed with the M05 safety posture FIRST
 * (every entry checked — an unsafe entry ANYWHERE rejects the whole
 * archive: malformed structure, multi-disk, zip64, encrypted,
 * unsupported methods, unsafe names, symlink/special modes, nested
 * archives, per-entry ratio bombs, aggregate uncompressed bombs,
 * entry-count bombs, duplicate normalized paths). ONLY the
 * allowlisted font entries (.otf/.ttf/.woff/.woff2) are then
 * extracted: local header located, method 0 stored / method 8
 * gzinflate, CRC-32 verified against the declared value, size
 * verified, per-entry byte cap (MAX_UPLOAD_BYTES — the same ceiling an
 * uploaded font could reach), MAGIC BYTES verified (the extension is
 * never trusted alone), canonicalized collision-free targets inside
 * a FRESH per-job workspace, realpath containment + symlink refusal
 * (a symlinked workspace base or intermediate fails closed), and a
 * deterministic name-sorted selection order.
 *
 * The callback shape makes the finally-cleanup structural: the
 * workspace is ALWAYS removed — success, refusal, consumer failure.
 *
 * @covers S3-M13
 */
final class SafePackageExtractor implements SafePackageExtractorInterface
{
    private const EOCD_MIN_BYTES = 22;

    private const EOCD_TAIL_WINDOW = 65535;

    private const CENTRAL_ENTRY_FIXED_BYTES = 46;

    private const LOCAL_HEADER_FIXED_BYTES = 30;

    private const ZIP64_MARKER = 0xFFFFFFFF;

    /** The font-family magic signatures (mirrors AssetRules::FORMATS' font-binary block). */
    private const SFNT_MAGICS = ["\x00\x01\x00\x00", 'OTTO'];

    private const FONT_EXTENSIONS = ['otf', 'ttf', 'woff', 'woff2'];

    public function __construct(
        private readonly int $maxEntries = AssetRules::MAX_ARCHIVE_ENTRIES,
        private readonly int $maxUncompressedBytes = AssetRules::MAX_ARCHIVE_UNCOMPRESSED_BYTES,
        private readonly int $maxCompressionRatio = AssetRules::MAX_ARCHIVE_COMPRESSION_RATIO,
        private readonly ?string $workspaceBaseDir = null,
    ) {
    }

    public function extractFontFiles(string $archiveLocalPath, callable $consumer): mixed
    {
        $workspace = $this->createWorkspace();

        try {
            $entries = $this->scanEntries($archiveLocalPath);

            $extracted = [];

            foreach ($entries as $entry) {
                if ($entry['isFont']) {
                    $extracted[] = $this->extractEntry($archiveLocalPath, $entry, $workspace);
                }
            }

            usort($extracted, static fn (ExtractedFontFile $a, ExtractedFontFile $b): int => strcmp($a->originalName, $b->originalName));

            return $consumer($extracted);
        } finally {
            $this->removeWorkspace($workspace);
        }
    }

    // ----------------------------------------------------------------
    // The central-directory scan (the M05 safety posture, fail-closed)
    // ----------------------------------------------------------------

    /**
     * @return list<array{name: string, method: int, compSize: int, uncompSize: int, crc: int, localOffset: int, isFont: bool, canonical: string}>
     */
    private function scanEntries(string $archiveLocalPath): array
    {
        $handle = @fopen($archiveLocalPath, 'rb');

        if ($handle === false) {
            throw UnsafePackageException::unsafe('the archive is unreadable');
        }

        try {
            $reader = $this->fileReader($handle);
            $length = (int) @filesize($archiveLocalPath);

            if ($length < self::EOCD_MIN_BYTES) {
                throw UnsafePackageException::unsafe('malformed structure (end-of-central-directory record not found)');
            }

            $tailLength = min($length, self::EOCD_MIN_BYTES + self::EOCD_TAIL_WINDOW);
            $tail       = $reader($length - $tailLength, $tailLength);
            $position   = strrpos($tail, "PK\x05\x06");

            if ($position === false || strlen($tail) - $position < self::EOCD_MIN_BYTES) {
                throw UnsafePackageException::unsafe('malformed structure (end-of-central-directory record not found)');
            }

            $eocd = unpack('vdisk/vcdDisk/ventriesThisDisk/vtotalEntries/VcdSize/VcdOffset', substr($tail, $position + 4, 18));

            if ($eocd === false || $eocd['disk'] !== 0 || $eocd['cdDisk'] !== 0) {
                throw UnsafePackageException::unsafe('malformed structure (multi-disk archives are unsupported)');
            }

            if ((int) $eocd['totalEntries'] > $this->maxEntries) {
                throw UnsafePackageException::unsafe('too many entries');
            }

            if ($eocd['cdOffset'] + $eocd['cdSize'] > $length) {
                throw UnsafePackageException::unsafe('malformed structure (central directory out of file bounds)');
            }

            $entries           = [];
            $seenCanonical     = [];
            $totalUncompressed = 0;
            $offset            = (int) $eocd['cdOffset'];
            $end               = (int) $eocd['cdOffset'] + (int) $eocd['cdSize'];
            $count             = 0;

            while ($offset < $end) {
                $header = $reader($offset, self::CENTRAL_ENTRY_FIXED_BYTES);

                if (strlen($header) < self::CENTRAL_ENTRY_FIXED_BYTES) {
                    throw UnsafePackageException::unsafe('malformed structure (truncated entry record)');
                }

                if (substr($header, 0, 4) !== "PK\x01\x02") {
                    throw UnsafePackageException::unsafe('malformed structure (entry signature mismatch)');
                }

                $entry = unpack(
                    'vversionMade/vversionNeeded/vflags/vmethod/vmodTime/vmodDate'
                    . '/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen'
                    . '/vdiskStart/vinternalAttrs/VextAttrs/VlocalOffset',
                    substr($header, 4),
                );

                $name = $reader($offset + self::CENTRAL_ENTRY_FIXED_BYTES, (int) $entry['nameLen']);

                if (strlen($name) < (int) $entry['nameLen']) {
                    throw UnsafePackageException::unsafe('malformed structure (truncated entry record)');
                }

                if (($entry['flags'] & 0x0001) !== 0) {
                    throw UnsafePackageException::unsafe(sprintf('entry "%s" is encrypted', $name));
                }

                if ($entry['compSize'] === self::ZIP64_MARKER || $entry['uncompSize'] === self::ZIP64_MARKER || $entry['localOffset'] === self::ZIP64_MARKER) {
                    throw UnsafePackageException::unsafe('malformed structure (zip64 archives are unsupported)');
                }

                if ($entry['method'] !== 0 && $entry['method'] !== 8) {
                    throw UnsafePackageException::unsafe(sprintf('entry "%s" uses an unsupported compression method', $name));
                }

                if ($this->entryNameIsUnsafe($name)) {
                    throw UnsafePackageException::unsafe(sprintf('entry "%s" declares an unsafe path (traversal, absolute, or device)', $name));
                }

                if ($this->entryModeIsSymlinkOrSpecial((int) $entry['extAttrs'])) {
                    throw UnsafePackageException::unsafe(sprintf('entry "%s" declares a symlink or special file', $name));
                }

                if (str_ends_with(strtolower($name), '.zip')) {
                    throw UnsafePackageException::unsafe(sprintf('entry "%s" is a nested archive', $name));
                }

                $compressed = max(1, (int) $entry['compSize']);

                if ((int) $entry['uncompSize'] > $compressed * $this->maxCompressionRatio) {
                    throw UnsafePackageException::unsafe(sprintf('entry "%s" declares a compression ratio beyond the ceiling', $name));
                }

                if ((int) $entry['uncompSize'] > AssetRules::MAX_UPLOAD_BYTES) {
                    throw UnsafePackageException::unsafe(sprintf('entry "%s" exceeds the per-entry size ceiling', $name));
                }

                $canonical = $this->canonicalize($name);

                if (isset($seenCanonical[$canonical])) {
                    throw UnsafePackageException::unsafe(sprintf('duplicate normalized path: entries "%s" and "%s" collide on "%s"', $seenCanonical[$canonical], $name, $canonical));
                }

                $seenCanonical[$canonical] = $name;

                $totalUncompressed += (int) $entry['uncompSize'];
                $count++;

                if ($count > $this->maxEntries) {
                    throw UnsafePackageException::unsafe('too many entries');
                }

                $entries[] = [
                    'name'         => $name,
                    'method'       => (int) $entry['method'],
                    'compSize'     => (int) $entry['compSize'],
                    'uncompSize'   => (int) $entry['uncompSize'],
                    'crc'          => (int) $entry['crc'],
                    'localOffset'  => (int) $entry['localOffset'],
                    'isFont'       => in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::FONT_EXTENSIONS, true),
                    'canonical'    => $canonical,
                ];

                $offset += self::CENTRAL_ENTRY_FIXED_BYTES + (int) $entry['nameLen'] + (int) $entry['extraLen'] + (int) $entry['commentLen'];
            }

            if ($count !== (int) $eocd['totalEntries']) {
                throw UnsafePackageException::unsafe('malformed structure (entry count does not match the central directory)');
            }

            if ($totalUncompressed > $this->maxUncompressedBytes) {
                throw UnsafePackageException::unsafe('the total uncompressed size is beyond the ceiling');
            }

            return $entries;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Extract ONE allowlisted entry into the workspace: local header,
     * inflate, CRC + size + magic verification, canonical target,
     * containment.
     *
     * @param array{name: string, method: int, compSize: int, uncompSize: int, crc: int, localOffset: int, isFont: bool, canonical: string} $entry
     */
    private function extractEntry(string $archiveLocalPath, array $entry, string $workspace): ExtractedFontFile
    {
        $handle = @fopen($archiveLocalPath, 'rb');

        if ($handle === false) {
            throw UnsafePackageException::unsafe('the archive is unreadable');
        }

        try {
            $reader  = $this->fileReader($handle);
            $local   = $reader($entry['localOffset'], self::LOCAL_HEADER_FIXED_BYTES);

            if (strlen($local) < self::LOCAL_HEADER_FIXED_BYTES || substr($local, 0, 4) !== "PK\x03\x04") {
                throw UnsafePackageException::unsafe('malformed structure (entry local header mismatch)');
            }

            $localHeader = unpack('vversion/vflags/vmethod/vmodTime/vmodDate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen', substr($local, 4));

            $dataOffset = $entry['localOffset'] + self::LOCAL_HEADER_FIXED_BYTES + (int) $localHeader['nameLen'] + (int) $localHeader['extraLen'];
            $compressed = $reader($dataOffset, $entry['compSize']);

            if (strlen($compressed) < $entry['compSize']) {
                throw UnsafePackageException::unsafe(sprintf('entry "%s" is truncated', $entry['name']));
            }

            $content = $entry['method'] === 0
                ? $compressed
                : @gzinflate($compressed, $entry['uncompSize']);

            if ($content === false || $content === null) {
                throw UnsafePackageException::unsafe(sprintf('entry "%s" failed to inflate', $entry['name']));
            }

            if (strlen($content) !== $entry['uncompSize']) {
                throw UnsafePackageException::unsafe(sprintf('entry "%s" size does not match the declaration', $entry['name']));
            }

            if (crc32($content) !== $entry['crc']) {
                throw UnsafePackageException::unsafe(sprintf('entry "%s" checksum mismatch (corrupt content)', $entry['name']));
            }

            if (! $this->contentMatchesFontMagic($content, $entry['name'])) {
                throw UnsafePackageException::unsafe(sprintf('entry "%s" content does not match the font magic bytes (extension is never trusted alone)', $entry['name']));
            }

            $target = $workspace . '/' . $entry['canonical'];

            $this->ensureContainedPath($target, $workspace);

            if (file_put_contents($target, $content, LOCK_EX) === false) {
                throw UnsafePackageException::unsafe(sprintf('entry "%s" could not be written to the workspace', $entry['name']));
            }

            $real = realpath($target);

            if ($real === false || ! str_starts_with($real, $workspace . DIRECTORY_SEPARATOR)) {
                throw UnsafePackageException::unsafe(sprintf('entry "%s" escaped the workspace containment', $entry['name']));
            }

            return new ExtractedFontFile($entry['name'], $target, strlen($content));
        } finally {
            fclose($handle);
        }
    }

    /**
     * The created PARENT path must never ride a symlink: every
     * intermediate DIRECTORY component of the canonical target is
     * checked (is_link) and created fresh under the workspace — the
     * file's own basename is NEVER created as a directory.
     */
    private function ensureContainedPath(string $target, string $workspace): void
    {
        $relative = substr($target, strlen($workspace) + 1);
        $segments = explode('/', $relative);

        // Drop the file's own basename: only its PARENT chain is directories.
        array_pop($segments);

        $current = $workspace;

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            $current .= '/' . $segment;

            if (is_link($current)) {
                throw UnsafePackageException::unsafe('the workspace path contains a symlink (fail-closed)');
            }

            if (! is_dir($current) && ! mkdir($current, 0700, true) && ! is_dir($current)) {
                throw UnsafePackageException::unsafe('the workspace path could not be created');
            }
        }
    }

    /** The per-extension magic verification (mirrors AssetRules::FORMATS' font-binary signatures). */
    private function contentMatchesFontMagic(string $content, string $name): bool
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $prefix    = substr($content, 0, 4);

        return match ($extension) {
            'otf', 'ttf' => in_array($prefix, self::SFNT_MAGICS, true),
            'woff'      => $prefix === 'wOFF',
            'woff2'     => $prefix === 'wOF2',
            default     => false,
        };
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
     * (set by Unix creators). Symlinks and special files are refused.
     */
    private function entryModeIsSymlinkOrSpecial(int $extAttrs): bool
    {
        $type = ($extAttrs >> 16) & 0xF000;

        return in_array($type, [0xA000, 0xC000, 0x2000, 0x6000, 0x1000], true);
    }

    /** Normalize separators + drop the '.' segments (the collision surface). */
    private function canonicalize(string $name): string
    {
        $segments = [];

        foreach (explode('/', str_replace('\\', '/', $name)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /** The FRESH per-job workspace (minimal permission, unique name, fail-closed on a symlinked base). */
    private function createWorkspace(): string
    {
        $base = $this->workspaceBaseDir ?? sys_get_temp_dir();

        if (is_link($base)) {
            throw UnsafePackageException::unsafe('the workspace base path is a symlink (fail-closed)');
        }

        $workspace = rtrim($base, DIRECTORY_SEPARATOR) . '/fm-s3m13-' . bin2hex(random_bytes(8));

        if (! is_dir($workspace) && ! mkdir($workspace, 0700, true) && ! is_dir($workspace)) {
            throw UnsafePackageException::unsafe('the workspace could not be created');
        }

        return $workspace;
    }

    /** The structural finally-cleanup: the workspace is ALWAYS removed. */
    private function removeWorkspace(string $workspace): void
    {
        if (! is_dir($workspace)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($workspace, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($workspace);
    }

    /**
     * The positioned file reader over ONE shared handle (opened once,
     * closed by the caller's finally).
     *
     * @return \Closure(int, int): string
     */
    private function fileReader($handle): \Closure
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
