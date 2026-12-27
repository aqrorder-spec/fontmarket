<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * Scripted storage adapter for the Delivery unit lane (STR-008):
 * presign() answers by the canPresign flag (presigned vs proxied
 * posture); get() returns the canned bytes; everything else no-ops.
 */
final class FakeStorageAdapter implements StorageAdapterInterface
{
    public function __construct(
        private readonly bool $canPresign = false,
        private readonly string $bytes = 'FONTBYTES',
    ) {
    }

    public function bucketName(): string
    {
        return 'fake-bucket';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        // No-op (Delivery never writes objects).
    }

    public function get(string $objectKey): ?string
    {
        return $this->bytes;
    }

    public function exists(string $objectKey): bool
    {
        return true;
    }

    public function delete(string $objectKey): void
    {
        // No-op.
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        // No-op.
    }

    public function localReadablePath(string $objectKey): string
    {
        return sys_get_temp_dir() . '/fontmarket-delivery-fake-' . hash('sha256', $objectKey);
    }

    public function releaseLocalPath(string $path): void
    {
        // No-op (Delivery never materializes temp copies).
    }

    /** S3-M03 streaming seam: serves the canned bytes to the stream. */
    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        fwrite($destination, $this->bytes);
    }

    public function sizeBytes(string $objectKey): ?int
    {
        return strlen($this->bytes);
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        if (! $this->canPresign || $method !== 'GET') {
            return null;
        }

        // Deliberately recognizable in tests asserting URL redaction.
        return 'https://storage.example.test/signed/' . rawurlencode($objectKey) . '?ttl=' . $ttlSeconds;
    }
}
