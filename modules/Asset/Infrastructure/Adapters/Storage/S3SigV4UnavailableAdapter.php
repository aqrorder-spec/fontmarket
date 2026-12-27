<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * Placeholder S3 adapter (STR-003 seam carrier; NO AWS SDK dependency in
 * this branch — hard rule: composer.json untouched).
 *
 * Every storage operation throws: the MVP binds LocalFilesystemAdapter as
 * the default. Swapping to a real S3SigV4 adapter at owner deploy time is
 * a Config\Services binding change only (Modules\Asset\Config\Services::
 * storageAdapter factory).
 *
 * The class intentionally implements the FULL S3PresignedAdapterInterface
 * contract (instead of an empty stub) so static analysis catches signature
 * drift between the seam and the future real adapter.
 *
 * @covers STR-003
 */
final class S3SigV4UnavailableAdapter implements S3PresignedAdapterInterface
{
    public function bucketName(): string
    {
        return 's3-unavailable';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function get(string $objectKey): ?string
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function exists(string $objectKey): bool
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function delete(string $objectKey): void
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function localReadablePath(string $objectKey): string
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    /** S3-M03 streaming seam: the placeholder fails closed like every other operation. */
    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function releaseLocalPath(string $path): void
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function sizeBytes(string $objectKey): ?int
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function presignUpload(string $objectKey, string $contentType, int $ttlSeconds): array
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }

    public function presignDownload(string $objectKey, int $ttlSeconds, ?array $responseOverrides = null): array
    {
        throw PresignUnavailable::forAdapter('s3-sigv4-unavailable');
    }
}
