<?php

declare(strict_types=1);

namespace Tests\Support\CommerceE2E;

use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use RuntimeException;

/**
 * CommerceE2E external boundary: the REAL local filesystem adapter behind a
 * transport that refuses every write — a storage provider outage. Reads
 * behave exactly as in production (everything else is delegated).
 */
final class FailingPutStorage implements StorageAdapterInterface
{
    private LocalFilesystemAdapter $inner;

    public function __construct(string $baseDir)
    {
        $this->inner = new LocalFilesystemAdapter($baseDir);
    }

    public function bucketName(): string
    {
        return $this->inner->bucketName();
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        throw new RuntimeException('E2E storage outage: the transport refused the write.');
    }

    public function get(string $objectKey): ?string
    {
        return $this->inner->get($objectKey);
    }

    public function exists(string $objectKey): bool
    {
        return $this->inner->exists($objectKey);
    }

    public function delete(string $objectKey): void
    {
        $this->inner->delete($objectKey);
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        $this->inner->copy($sourceKey, $targetKey, $options);
    }

    public function localReadablePath(string $objectKey): string
    {
        return $this->inner->localReadablePath($objectKey);
    }

    public function releaseLocalPath(string $path): void
    {
        $this->inner->releaseLocalPath($path);
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        $this->inner->readToStream($objectKey, $destination, $maxBytes);
    }

    public function sizeBytes(string $objectKey): ?int
    {
        return $this->inner->sizeBytes($objectKey);
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        return $this->inner->presign($objectKey, $method, $ttlSeconds);
    }
}
