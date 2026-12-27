<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * ERN-7 instrumentation: a STATIC-counting storage adapter spy, bindable
 * through Asset Services::bind (which constructs bound classes without
 * arguments), so feature tests can prove the render path of critical
 * storefront pages never touches object storage.
 *
 * Behavior is intentionally inert (render-path assertions expect ZERO
 * calls); every interface method records its invocation and returns a
 * benign stand-in value.
 */
final class CountingStorageAdapter implements StorageAdapterInterface
{
    /** @var array<string, int> method name => invocation count (process-wide) */
    public static array $calls = [];

    public static function callsOf(string $method): int
    {
        return self::$calls[$method] ?? 0;
    }

    public static function totalCalls(): int
    {
        return array_sum(self::$calls);
    }

    public static function reset(): void
    {
        self::$calls = [];
    }

    private static function tap(string $method): void
    {
        self::$calls[$method] = (self::$calls[$method] ?? 0) + 1;
    }

    public function bucketName(): string
    {
        self::tap(__FUNCTION__);

        return 'counting-spy';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        self::tap(__FUNCTION__);
    }

    public function get(string $objectKey): ?string
    {
        self::tap(__FUNCTION__);

        return null;
    }

    public function exists(string $objectKey): bool
    {
        self::tap(__FUNCTION__);

        return false;
    }

    public function delete(string $objectKey): void
    {
        self::tap(__FUNCTION__);
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        self::tap(__FUNCTION__);
    }

    public function localReadablePath(string $objectKey): string
    {
        self::tap(__FUNCTION__);

        return '/dev/null';
    }

    public function releaseLocalPath(string $path): void
    {
        self::tap(__FUNCTION__);
        // No-op spy (the local-adapter live-object contract).
    }

    /** S3-M03 streaming seam: records the invocation (benign no-op stand-in). */
    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        self::tap(__FUNCTION__);
    }

    public function sizeBytes(string $objectKey): ?int
    {
        self::tap(__FUNCTION__);

        return null;
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        self::tap(__FUNCTION__);

        return null;
    }
}
