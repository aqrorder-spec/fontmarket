<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * A storage double whose delete() always throws (S3-M09 lanes: the
 * durable retry ledger's failure semantics). Every other method is
 * unused by the retry lanes and fails the lane loudly if called.
 *
 * @covers S3-M09
 */
final class FailingDeleteStorage implements StorageAdapterInterface
{
    public function __construct(
        private readonly string $failureMessage = 'storage delete failed',
    ) {
    }

    public function bucketName(): string
    {
        return 'failing-delete';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        throw new \RuntimeException('unused by the retry lanes');
    }

    public function get(string $objectKey): ?string
    {
        throw new \RuntimeException('unused by the retry lanes');
    }

    public function exists(string $objectKey): bool
    {
        throw new \RuntimeException('unused by the retry lanes');
    }

    public function delete(string $objectKey): void
    {
        throw new \RuntimeException($this->failureMessage);
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        throw new \RuntimeException('unused by the retry lanes');
    }

    public function localReadablePath(string $objectKey): string
    {
        throw new \RuntimeException('unused by the retry lanes');
    }

    public function releaseLocalPath(string $path): void
    {
        throw new \RuntimeException('unused by the retry lanes');
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        throw new \RuntimeException('unused by the retry lanes');
    }

    public function sizeBytes(string $objectKey): ?int
    {
        throw new \RuntimeException('unused by the retry lanes');
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        throw new \RuntimeException('unused by the retry lanes');
    }
}
