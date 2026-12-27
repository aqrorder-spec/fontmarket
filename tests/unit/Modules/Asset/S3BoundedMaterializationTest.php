<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageSizeCapExceededException;
use Modules\Asset\Infrastructure\Adapters\Storage\TemporaryWorkspace;
use Tests\Support\Asset\S3FakeTransport;
use Tests\Support\TestCase;

/**
 * S3-M03 (work order §5; AST-S3-05): the BOUNDED materialization —
 * `localReadablePath()` on the S3 adapter is HEAD-first (the size gate
 * resolves BEFORE any byte transfers), STREAMED (the bytes go to the
 * temp file through the transport's streaming seam — the
 * `get()` → `tempnam` → `file_put_contents` double in-memory copy is
 * GONE), FINALLY-cleaned (a failed transfer leaves no fm-s3-* residue),
 * and CAPPED per-process (a caller that never releases cannot leak an
 * unbounded number of materializations).
 *
 * MOCK lanes (scripted fake transport): request/response CONTRACTS
 * only — live S3 verification is owner-side per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers S3-M03 (AST-S3-05)
 */
final class S3BoundedMaterializationTest extends TestCase
{
    private const OBJECT_KEY = 'private-master/0123456789abcdefghijkL.otf';

    private S3FakeTransport $transport;

    private S3SigV4Adapter $adapter;

    private TemporaryWorkspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        TemporaryWorkspace::reset();

        $this->transport = new S3FakeTransport();

        // Small bounds so the guard lanes are observable: a 128-byte
        // materialization ceiling and a 2-file concurrency budget.
        $this->workspace = new TemporaryWorkspace(maxConcurrentFiles: 2, maxFileBytes: 128);

        $this->adapter = new S3SigV4Adapter(
            'example-bucket',
            'us-east-1',
            new S3SigV4Signer('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1'),
            $this->transport,
            workspace: $this->workspace,
        );
    }

    protected function tearDown(): void
    {
        TemporaryWorkspace::reset();

        parent::tearDown();
    }

    private function scriptAMaterialization(string $body): void
    {
        // HEAD (the pre-download size gate) then the streamed GET.
        $this->transport->queueResponse(200, '', ['content-length' => (string) strlen($body)]);
        $this->transport->queueResponse(200, $body);
    }

    public function testLocalReadablePathStreamsTheObjectToATempFile(): void
    {
        $body = "S3-M03-\x00\x01\x00\x00-materialized";

        $this->scriptAMaterialization($body);

        $path = $this->adapter->localReadablePath(self::OBJECT_KEY);

        self::assertFileExists($path);
        self::assertSame($body, (string) file_get_contents($path), 'The materialized temp file holds the streamed bytes.');
        self::assertSame(1, $this->transport->streamCalls, 'The bytes arrived through the STREAMING seam (never a buffered body string).');

        $this->adapter->releaseLocalPath($path);

        self::assertFileDoesNotExist($path, 'releaseLocalPath removes the materialized copy (AST-DC-04 contract).');
    }

    public function testAnOversizedObjectIsRefusedBeforeAnyByteTransfers(): void
    {
        // HEAD answers a size OVER the workspace bound: the refusal must
        // fire with ZERO streamed transfers.
        $this->transport->queueResponse(200, '', ['content-length' => '129']);

        try {
            $this->adapter->localReadablePath(self::OBJECT_KEY);
            self::fail('An over-bound object must be refused before download.');
        } catch (StorageSizeCapExceededException) {
            // the typed pre-download refusal
        }

        self::assertSame(0, $this->transport->streamCalls, 'NO bytes transferred — the size guard fired BEFORE the download (AST-DC-06 pattern).');
        self::assertSame(1, $this->transport->bufferedCalls(), 'Only the HEAD probe ran on the buffered lane.');
    }

    public function testAMissingObjectFailsClosed(): void
    {
        $this->transport->queueResponse(404);

        $this->expectException(StorageAdapterException::class);
        $this->expectExceptionMessage('does not exist');

        $this->adapter->localReadablePath(self::OBJECT_KEY);
    }

    public function testAMaterializationFailureLeavesNoTempResidue(): void
    {
        $before = glob(sys_get_temp_dir() . '/fm-s3-*') ?: [];

        $this->transport->queueResponse(200, '', ['content-length' => '32']);
        // The streamed GET dies mid-transfer (transport-level failure).
        $this->transport->queueFailure();

        try {
            $this->adapter->localReadablePath(self::OBJECT_KEY);
            self::fail('A transport failure must fail closed.');
        } catch (StorageAdapterException) {
            // expected: the failure surfaces through the adapter seam
        }

        $after = glob(sys_get_temp_dir() . '/fm-s3-*') ?: [];
        $residue = array_diff(array_map('basename', $after), array_map('basename', $before));

        self::assertSame([], array_values($residue), 'A failed materialization leaves NO new fm-s3-* temp residue (finally-cleanup).');
    }

    public function testConcurrentMaterializationsAreCappedPerProcess(): void
    {
        $this->scriptAMaterialization('first-materialization-body-32-bytes!');
        $this->scriptAMaterialization('second-materialization-body.');

        $first  = $this->adapter->localReadablePath(self::OBJECT_KEY);
        $second = $this->adapter->localReadablePath(self::OBJECT_KEY);

        self::assertNotSame($first, $second);

        // The workspace budget (2) is exhausted: the third materialization
        // is refused BEFORE any network transfer.
        try {
            $this->adapter->localReadablePath(self::OBJECT_KEY);
            self::fail('The concurrency budget must fail closed when exhausted.');
        } catch (StorageAdapterException $exception) {
            self::assertStringContainsString('materialization', $exception->getMessage());
        }

        self::assertSame(2, $this->transport->streamCalls, 'No third transfer was started.');
        self::assertSame(2, $this->transport->bufferedCalls(), 'No third HEAD probe was started (the refusal fired before any network I/O).');

        $this->adapter->releaseLocalPath($first);
        $this->adapter->releaseLocalPath($second);
    }

    public function testReleaseRestoresTheConcurrencyBudget(): void
    {
        $this->scriptAMaterialization('first-materialization-body-32-bytes!');
        $this->scriptAMaterialization('second-materialization-body.');
        $this->scriptAMaterialization('third-after-release---------ok!');

        $first  = $this->adapter->localReadablePath(self::OBJECT_KEY);
        $second = $this->adapter->localReadablePath(self::OBJECT_KEY);

        $this->adapter->releaseLocalPath($first);

        $third = $this->adapter->localReadablePath(self::OBJECT_KEY);

        self::assertFileExists($third);

        $this->adapter->releaseLocalPath($second);
        $this->adapter->releaseLocalPath($third);
    }

    // ----------------------------------------------------------------
    // Crash recovery (TemporaryWorkspace::sweepStale)
    // ----------------------------------------------------------------

    public function testSweepStaleRemovesOnlyStaleMaterializations(): void
    {
        $stale   = tempnam(sys_get_temp_dir(), 'fm-s3-');
        $fresh   = tempnam(sys_get_temp_dir(), 'fm-s3-');
        $foreign = tempnam(sys_get_temp_dir(), 'fm-other-');

        // The stale file simulates a worker killed mid-download (an hour
        // old, no DB anchor); the fresh one is an in-flight materialization.
        touch($stale, time() - 7200);

        $swept = TemporaryWorkspace::sweepStale(3600);

        self::assertGreaterThanOrEqual(1, $swept, 'The stale fm-s3-* file was swept.');
        self::assertFileDoesNotExist($stale, 'The crashed worker\'s temp file was recovered.');
        self::assertFileExists($fresh, 'A live materialization is never touched by the sweep.');
        self::assertFileExists($foreign, 'Foreign temp files are out of the sweep\'s scope.');

        unlink($fresh);
        unlink($foreign);
    }
}
