<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageSizeCapExceededException;
use Tests\Support\Asset\S3FakeTransport;
use Tests\Support\TestCase;

/**
 * S3-M03 (work order §5; AST-S3-05): the STREAMING read primitive —
 * `readToStream()` streams object bytes into a caller-owned writable
 * destination WITHOUT any whole-body PHP string, and its failure
 * mappings stay fail-closed (the localReadablePath contract, never
 * get()'s nullable).
 *
 * The S3 lanes script the fake transport (MOCK — request/response
 * CONTRACTS only; live S3 verification is owner-side per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md); the local lanes run the
 * REAL LocalFilesystemAdapter over a temp base dir.
 *
 * @covers S3-M03 (AST-S3-05)
 */
final class S3StreamingReadTest extends TestCase
{
    private const OBJECT_KEY = 'private-master/0123456789abcdefghijkL.otf';

    private S3FakeTransport $transport;

    private S3SigV4Adapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new S3FakeTransport();

        $this->adapter = new S3SigV4Adapter(
            'example-bucket',
            'us-east-1',
            new S3SigV4Signer('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1'),
            $this->transport,
        );
    }

    private function destinationHandle(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'fm-s3m03-read-');

        $handle = fopen($path, 'wb');

        if ($handle === false) {
            self::fail('could not open a streaming destination');
        }

        return [$handle, $path];
    }

    public function testReadToStreamWritesTheObjectBytesToTheDestination(): void
    {
        $body = "OTF-STREAM-BYTES-\x00\x01\x00\x00-tail";

        $this->transport->queueResponse(200, $body);

        [$handle, $path] = $this->destinationHandle();

        try {
            $this->adapter->readToStream(self::OBJECT_KEY, $handle);
        } finally {
            fclose($handle);
        }

        self::assertSame($body, (string) file_get_contents($path), 'The streamed destination holds exactly the object bytes.');
        unlink($path);

        // THE invariant (AST-S3-05): the read ran on the STREAMING seam —
        // the buffered send() lane was never involved.
        self::assertSame(1, $this->transport->streamCalls, 'The streaming transport seam carried the read.');
        self::assertSame(0, $this->transport->bufferedCalls(), 'The buffered send() lane never ferried the object body (AST-S3-05).');
    }

    public function testReadToStreamMapsAMissingObjectFailClosed(): void
    {
        $this->transport->queueResponse(404);

        [$handle, $path] = $this->destinationHandle();

        try {
            $this->adapter->readToStream(self::OBJECT_KEY, $handle);
            self::fail('A missing object must fail closed, never return an empty stream.');
        } catch (StorageAdapterException $exception) {
            self::assertStringContainsString('does not exist', $exception->getMessage());
        } finally {
            fclose($handle);
        }

        unlink($path);
    }

    public function testReadToStreamMapsAServerErrorFailClosed(): void
    {
        $this->transport->queueResponse(500);

        [$handle, $path] = $this->destinationHandle();

        try {
            $this->adapter->readToStream(self::OBJECT_KEY, $handle);
            self::fail('A 5xx answer must fail closed.');
        } catch (StorageAdapterException $exception) {
            self::assertStringContainsString('HTTP 500', $exception->getMessage());
        } finally {
            fclose($handle);
        }

        unlink($path);
    }

    public function testReadToStreamEnforcesTheInFlightByteCap(): void
    {
        $this->transport->queueResponse(200, str_repeat('A', 128));

        [$handle, $path] = $this->destinationHandle();

        try {
            $this->adapter->readToStream(self::OBJECT_KEY, $handle, 127);
            self::fail('An object exceeding the in-flight cap must abort the transfer.');
        } catch (StorageSizeCapExceededException $aborted) {
            // the typed in-flight cap — even an indeterminate HEAD size
            // can never overflow the worker.
            self::assertStringContainsString('127 bytes cap', $aborted->getMessage());
        } finally {
            fclose($handle);
        }

        unlink($path);
    }

    // ----------------------------------------------------------------
    // Local adapter lane (real filesystem)
    // ----------------------------------------------------------------

    public function testLocalReadToStreamCopiesTheObjectWithoutGet(): void
    {
        SpyLocalReadStream::reset();

        $baseDir = sys_get_temp_dir() . '/fm-s3m03-local-' . bin2hex(random_bytes(4));
        $storage = new SpyLocalReadStream(new LocalFilesystemAdapter($baseDir));

        $storage->put(self::OBJECT_KEY, "LOCAL-STREAM-\x00\x01\x00\x00-tail", 'font/otf');

        $path = tempnam(sys_get_temp_dir(), 'fm-s3m03-dest-');
        $handle = fopen($path, 'wb');

        try {
            $storage->readToStream(self::OBJECT_KEY, $handle);
        } finally {
            fclose($handle);
        }

        self::assertSame("LOCAL-STREAM-\x00\x01\x00\x00-tail", (string) file_get_contents($path));
        self::assertSame(0, SpyLocalReadStream::$getCalls, 'The local streaming copy never materializes a whole-body string (get() stays at zero).');

        $storage->delete(self::OBJECT_KEY);
        unlink($path);
        self::removeDir($baseDir);
    }

    public function testLocalReadToStreamAbortsWhenTheCapIsExceeded(): void
    {
        $baseDir = sys_get_temp_dir() . '/fm-s3m03-local-' . bin2hex(random_bytes(4));
        $storage = new LocalFilesystemAdapter($baseDir);

        $storage->put(self::OBJECT_KEY, str_repeat('B', 64), 'font/otf');

        $path = tempnam(sys_get_temp_dir(), 'fm-s3m03-dest-');
        $handle = fopen($path, 'wb');

        try {
            $storage->readToStream(self::OBJECT_KEY, $handle, 63);
            self::fail('An object over the cap must abort mid-stream.');
        } catch (StorageSizeCapExceededException $aborted) {
            // the typed in-flight cap — the local lane aborts mid-copy too
            self::assertStringContainsString('63 bytes cap', $aborted->getMessage());
        } finally {
            fclose($handle);
        }

        unlink($path);
        $storage->delete(self::OBJECT_KEY);
        self::removeDir($baseDir);
    }

    public function testLocalReadToStreamFailsClosedOnAMissingObject(): void
    {
        $baseDir = sys_get_temp_dir() . '/fm-s3m03-local-' . bin2hex(random_bytes(4));
        $storage = new LocalFilesystemAdapter($baseDir);

        $path = tempnam(sys_get_temp_dir(), 'fm-s3m03-dest-');
        $handle = fopen($path, 'wb');

        try {
            $storage->readToStream(self::OBJECT_KEY, $handle);
            self::fail('A missing object must fail closed.');
        } catch (StorageAdapterException $exception) {
            self::assertStringContainsString('does not exist', $exception->getMessage());
        } finally {
            fclose($handle);
        }

        unlink($path);
        self::removeDir($baseDir);
    }

    private static function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($dir);
    }
}

/**
 * Local-adapter spy for the get()-never proof (composition, not
 * inheritance — LocalFilesystemAdapter is final): every read goes
 * through the streaming seam; a whole-body get() on this path is a
 * regression.
 */
final class SpyLocalReadStream implements StorageAdapterInterface
{
    public static int $getCalls = 0;

    public function __construct(private readonly LocalFilesystemAdapter $inner)
    {
    }

    public static function reset(): void
    {
        self::$getCalls = 0;
    }

    public function get(string $objectKey): ?string
    {
        self::$getCalls++;

        return $this->inner->get($objectKey);
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        $this->inner->readToStream($objectKey, $destination, $maxBytes);
    }

    public function bucketName(): string
    {
        return $this->inner->bucketName();
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $this->inner->put($objectKey, $bytes, $contentType);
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

    public function sizeBytes(string $objectKey): ?int
    {
        return $this->inner->sizeBytes($objectKey);
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        return $this->inner->presign($objectKey, $method, $ttlSeconds);
    }
}
