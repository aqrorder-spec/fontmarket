<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

use Modules\Asset\Domain\Enums\AssetVisibility;

/**
 * Default local-filesystem storage adapter (STR-001 dev posture; MVP
 * app-mediated uploads).
 *
 * Layout: <baseDir>/<visibility-root>/<opaque-id>.<ext> where baseDir is
 * writable/uploads/assets by default (CONVENTIONS.md never-commit rule for
 * writable/). The four visibility roots (PRD §6.8 pemisahan asset) each
 * get their own subdirectory — public/ vs private-master/ vs
 * quarantine-staging/ vs derived/ never mix.
 *
 * STR-001 note: in this dev posture EVERY root is private-by-construction
 * (writable/ is never web-served); the production "Bucket private, Block
 * Public Access, IAM minimum privilege" acceptance is realized by the
 * owner-deployed S3 adapter + bucket policy, not by this adapter. Public
 * class delivery (CDN origin) is a Delivery/infra concern — masters are
 * never exposed (font preview safety, PRD §6.8).
 *
 * Key safety: keys must match the server-minted shape
 * ^[a-z0-9-]+/[0-9A-Za-z]{22}\.[a-z0-9]{1,8}$ — path traversal material
 * ('..', leading '/', backslashes, null bytes) is rejected before any
 * filesystem touch.
 *
 * @covers STR-001 STR-002 STR-007
 */
final class LocalFilesystemAdapter implements StorageAdapterInterface
{
    private const KEY_PATTERN = '#^[a-z0-9-]+/[0-9A-Za-z]{22}\.[a-z0-9]{1,8}$#';

    private readonly string $baseDir;

    /**
     * @param string|null $baseDir override for tests; defaults to
     *                              writable/uploads/assets (WRITEPATH — the
     *                              framework's WRITABLEPATH no longer exists)
     */
    public function __construct(?string $baseDir = null)
    {
        $this->baseDir = rtrim($baseDir ?? (defined('WRITEPATH') ? WRITEPATH . 'uploads/assets' : sys_get_temp_dir() . '/fontmarket-assets'), '/');
        $this->ensureRoots();
    }

    public function bucketName(): string
    {
        return 'local';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $path = $this->absolutePathOf($objectKey);
        $this->ensureDirectory(dirname($path));

        // Atomic write: temp file + rename so readers never see halves.
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($tmp, $bytes) === false) {
            throw StorageAdapterException::writeFailed($objectKey, 'temp write failed');
        }

        if (! @rename($tmp, $path)) {
            @unlink($tmp);

            throw StorageAdapterException::writeFailed($objectKey, 'rename failed');
        }
    }

    public function get(string $objectKey): ?string
    {
        $path = $this->absolutePathOf($objectKey);

        if (! is_file($path)) {
            return null;
        }

        $bytes = @file_get_contents($path);

        if ($bytes === false) {
            throw StorageAdapterException::readFailed($objectKey, 'unreadable file');
        }

        return $bytes;
    }

    public function exists(string $objectKey): bool
    {
        return is_file($this->absolutePathOf($objectKey));
    }

    public function delete(string $objectKey): void
    {
        $path = $this->absolutePathOf($objectKey);

        if (is_file($path) && ! @unlink($path)) {
            throw StorageAdapterException::writeFailed($objectKey, 'delete failed');
        }
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        $source = $this->absolutePathOf($sourceKey);

        if (! is_file($source)) {
            throw StorageAdapterException::missingObject($sourceKey);
        }

        $target = $this->absolutePathOf($targetKey);
        $this->ensureDirectory(dirname($target));

        // Copy (not move): the quarantine source stays intact (STR-007
        // posture — nothing that ever existed is destroyed by promotion).
        //
        // S3-M04 (AST-S3-02): a filesystem has no object-metadata store —
        // the options are ACCEPTED (the interface contract) and the copy
        // stays byte-identical; the DB version row remains the metadata
        // authority in the local posture.
        if (! @copy($source, $target)) {
            throw StorageAdapterException::writeFailed($targetKey, 'copy failed');
        }
    }

    public function localReadablePath(string $objectKey): string
    {
        $path = $this->absolutePathOf($objectKey);

        if (! is_file($path)) {
            throw StorageAdapterException::missingObject($objectKey);
        }

        return $path;
    }

    /**
     * S3-M03 STREAMING read (AST-S3-05): copy the object's bytes into the
     * caller-owned writable destination in bounded 64KB chunks — the
     * object never becomes a whole-body PHP string on this lane either.
     * A missing object fails closed (the localReadablePath contract);
     * the optional in-flight cap aborts mid-copy with the typed
     * StorageSizeCapExceededException.
     *
     * @param resource $destination caller-owned writable stream
     */
    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        $path = $this->absolutePathOf($objectKey);

        if (! is_file($path)) {
            throw StorageAdapterException::missingObject($objectKey);
        }

        $source = @fopen($path, 'rb');

        if ($source === false) {
            throw StorageAdapterException::readFailed($objectKey, 'unreadable file');
        }

        $copied = 0;

        try {
            while (true) {
                $chunk = fread($source, 65536);

                if ($chunk === false) {
                    throw StorageAdapterException::readFailed($objectKey, 'stream read failed');
                }

                if ($chunk === '') {
                    break; // normal EOF
                }

                $copied += strlen($chunk);

                if ($maxBytes !== null && $copied > $maxBytes) {
                    throw StorageSizeCapExceededException::sizeCapExceeded($objectKey, $maxBytes);
                }

                $sent = 0;
                $len  = strlen($chunk);

                while ($sent < $len) {
                    $written = @fwrite($destination, substr($chunk, $sent));

                    if ($written === false || $written === 0) {
                        throw StorageAdapterException::readFailed($objectKey, 'destination stream refused the bytes');
                    }

                    $sent += $written;
                }
            }
        } finally {
            fclose($source);
        }
    }

    public function releaseLocalPath(string $path): void
    {
        // AST-DC-04: the local adapter's readable path IS the live object —
        // releasing it must be a no-op (unconditional unlink would destroy
        // the stored bytes).
    }

    public function sizeBytes(string $objectKey): ?int
    {
        $path = $this->absolutePathOf($objectKey);

        // AST-DC-06: stat without reading — the pre-read byte-cap guard.
        if (! is_file($path)) {
            return null;
        }

        $size = filesize($path);

        return $size === false ? null : (int) $size;
    }

    /**
     * Local dev posture: no presign capability — the server mediates bytes
     * (app-layer limits stay enforceable; PRD §6.8 presigned cautions).
     */
    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        return null;
    }

    /** Absolute filesystem path of a validated key (root dir + key). */
    private function absolutePathOf(string $objectKey): string
    {
        if (preg_match(self::KEY_PATTERN, $objectKey) !== 1) {
            throw StorageAdapterException::malformedKey($objectKey);
        }

        return $this->baseDir . '/' . $objectKey;
    }

    /** Create the four visibility roots on first use. */
    private function ensureRoots(): void
    {
        foreach (AssetVisibility::cases() as $visibility) {
            $this->ensureDirectory($this->baseDir . '/' . $visibility->pathRoot());
        }
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw StorageAdapterException::writeFailed($dir, 'cannot create directory');
        }
    }
}
