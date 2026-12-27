<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * The full storage surface with ONLY delete() failing (S3-M09's
 * capture-point lane: a promotion whose cleanup delete fails — the
 * machine runs end-to-end over the real local adapter, the delete
 * throws, the failure becomes durable retry work). Composition over
 * the real adapter (the final-class lesson: wrap, never extend).
 *
 * @covers S3-M09
 */
final class NoDeleteStorageAdapter implements StorageAdapterInterface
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
        $this->inner->put($objectKey, $bytes, $contentType);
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
        throw new \RuntimeException('delete refused: simulated storage failure');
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
