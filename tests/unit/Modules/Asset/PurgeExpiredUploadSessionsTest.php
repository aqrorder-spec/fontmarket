<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Commands\PurgeExpiredUploadSessions;
use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * AST-DC-01 lanes (Asset–S3 Distributed Consistency audit, batch B): the
 * STR-005 TTL-hygiene job now exists, runs the conditional per-row purge,
 * deletes the staged bytes WITH the rows, and audits every purged session.
 *
 * @covers STR-005 STR-002
 */
final class PurgeExpiredUploadSessionsTest extends TestCase
{
    private FakeUploadSessionRepository $sessions;

    private RecordingStorageAdapter $storage;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = new FakeUploadSessionRepository();
        $this->storage  = new RecordingStorageAdapter();
        $this->audit    = new SpyAuditWriter();
    }

    public function testExpiredPreCompletionSessionsArePurgedWithTheirStagedBytesAndAudited(): void
    {
        $initiated = $this->stageSession('initiated', '2026-12-17 10:00:00', stagingKey: 'quarantine-staging/aaaaaaaaaaaaaaaaaaaaaa.otf');
        $uploading = $this->stageSession('uploading', '2026-12-17 09:00:00', stagingKey: 'quarantine-staging/bbbbbbbbbbbbbbbbbbbbbb.zip');

        $summary = $this->command()->purge();

        self::assertSame(2, $summary['candidates']);
        self::assertSame(2, $summary['purged']);
        self::assertSame(2, $summary['objects_deleted']);
        self::assertSame(0, $summary['objects_failed']);

        self::assertNull($this->sessions->findById($initiated), 'The expired initiated row is purged.');
        self::assertNull($this->sessions->findById($uploading), 'The expired uploading row is purged (bytes may already be staged).');

        self::assertSame(
            ['quarantine-staging/aaaaaaaaaaaaaaaaaaaaaa.otf', 'quarantine-staging/bbbbbbbbbbbbbbbbbbbbbb.zip'],
            $this->storage->deletedKeys,
            'The staged bytes are deleted WITH their rows (the old purge leaked them forever).',
        );

        self::assertCount(2, $this->audit->records);
        self::assertSame('asset.upload_session_purged', $this->audit->records[0]['action']);
        self::assertSame($initiated, $this->audit->records[0]['target_id']);
        self::assertSame('initiated', $this->audit->records[0]['context']['status']);
        self::assertSame('2026-12-17 10:00:00', $this->audit->records[0]['context']['expires_at']);
    }

    public function testPostCompletionAndUnexpiredRowsAreNeverPurged(): void
    {
        $unexpired = $this->stageSession('initiated', '2027-01-01 10:00:00');
        $completed = $this->stageSession('uploaded', '2026-12-17 10:00:00');
        $terminal  = $this->stageSession('failed', '2026-12-17 10:00:00');

        $summary = $this->command()->purge();

        self::assertSame(0, $summary['candidates'], 'No candidate is expired pre-completion.');
        self::assertSame(0, $summary['purged']);

        self::assertNotNull($this->sessions->findById($unexpired));
        self::assertNotNull($this->sessions->findById($completed), 'Post-completion rows are machine history, never purge material.');
        self::assertNotNull($this->sessions->findById($terminal), 'Terminal rows stay as history.');
        self::assertSame([], $this->storage->deletedKeys);
        self::assertSame([], $this->audit->records);
    }

    public function testTheCompleteVsPurgeRaceIsResolvedByTheConditionalDelete(): void
    {
        // The row completes between the candidate select and the delete.
        $raced = $this->stageSession('initiated', '2026-12-17 10:00:00', stagingKey: 'quarantine-staging/cccccccccccccccccccccc.otf');

        $racy = new CompletingSessions($this->sessions, $raced);

        $summary = (new PurgeExpiredUploadSessions($racy, $this->storage, $this->audit, new FixedClock('2026-12-19 10:00:00')))->purge();

        self::assertSame(1, $summary['candidates']);
        self::assertSame(0, $summary['purged'], 'A row that completed between select and delete SURVIVES.');
        self::assertSame(0, $summary['objects_deleted']);

        self::assertNotNull($this->sessions->findById($raced), 'The completed row stays.');
        self::assertSame([], $this->storage->deletedKeys, 'Its staged bytes are never deleted.');
        self::assertSame([], $this->audit->records);
    }

    public function testAStorageDeleteFailureNeverThrowsAndStillAuditsThePurgedRow(): void
    {
        $expired = $this->stageSession('initiated', '2026-12-17 10:00:00', stagingKey: 'quarantine-staging/dddddddddddddddddddddd.ttf');

        $failing = new FailingDeleteStorageAdapter();

        $summary = (new PurgeExpiredUploadSessions($this->sessions, $failing, $this->audit, new FixedClock('2026-12-19 10:00:00')))->purge();

        self::assertSame(1, $summary['purged'], 'The DB purge stands even when the byte delete fails.');
        self::assertSame(0, $summary['objects_deleted']);
        self::assertSame(1, $summary['objects_failed'], 'The failure is counted (retried by the next sweep).');

        self::assertNull($this->sessions->findById($expired));
        self::assertCount(1, $this->audit->records, 'The purged row is still audited.');
    }

    public function testAnEmptySweepIsQuiet(): void
    {
        $summary = $this->command()->purge();

        self::assertSame(0, $summary['candidates']);
        self::assertSame(0, $summary['purged']);
        self::assertSame([], $this->storage->deletedKeys);
        self::assertSame([], $this->audit->records);
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    private function command(): PurgeExpiredUploadSessions
    {
        return new PurgeExpiredUploadSessions($this->sessions, $this->storage, $this->audit, new FixedClock('2026-12-19 10:00:00'));
    }

    /**
     * @return int the stored row id
     */
    private function stageSession(string $status, string $expiresAt, string $stagingKey = 'quarantine-staging/eeeeeeeeeeeeeeeeeeeeee.otf'): int
    {
        $session = \Modules\Asset\Domain\Entities\AssetUploadSession::fromRow([
            'id'            => null,
            'user_id'       => 7,
            'asset_id'      => null,
            'asset_class'   => 'private-master',
            'kind'          => 'font-file',
            'staging_key'   => $stagingKey,
            'status'        => $status,
            'expires_at'    => $expiresAt,
            'created_at'    => '2026-12-17 09:00:00',
            'updated_at'    => '2026-12-17 09:00:00',
        ]);

        $stored = $this->sessions->insert($session);

        return (int) $stored->id;
    }
}

/**
 * Recording storage adapter: deletions land in a public list for the
 * bytes-side assertions.
 */
final class RecordingStorageAdapter implements StorageAdapterInterface
{
    /** @var list<string> */
    public array $deletedKeys = [];

    public function bucketName(): string
    {
        return 'recording';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
    }

    public function get(string $objectKey): ?string
    {
        return null;
    }

    public function exists(string $objectKey): bool
    {
        return false;
    }

    public function delete(string $objectKey): void
    {
        $this->deletedKeys[] = $objectKey;
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
    }

    public function localReadablePath(string $objectKey): string
    {
        return '/dev/null';
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        // No-op double (purge lanes never stream).
    }

    public function releaseLocalPath(string $path): void
    {
    }

    public function sizeBytes(string $objectKey): ?int
    {
        return null;
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        return null;
    }
}

/** Storage adapter whose delete ALWAYS throws (the failure lane). */
final class FailingDeleteStorageAdapter implements StorageAdapterInterface
{
    public function bucketName(): string
    {
        return 'failing-delete';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
    }

    public function get(string $objectKey): ?string
    {
        return null;
    }

    public function exists(string $objectKey): bool
    {
        return false;
    }

    public function delete(string $objectKey): void
    {
        throw new \RuntimeException('storage unavailable (scripted failure)');
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
    }

    public function localReadablePath(string $objectKey): string
    {
        return '/dev/null';
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        // No-op double (purge lanes never stream).
    }

    public function releaseLocalPath(string $path): void
    {
    }

    public function sizeBytes(string $objectKey): ?int
    {
        return null;
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        return null;
    }
}

/**
 * Racy session gateway: the stored row COMPLETES between the candidate
 * select and the conditional delete (the complete-vs-purge race).
 */
final class CompletingSessions implements \Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface
{
    public function __construct(
        private readonly FakeUploadSessionRepository $inner,
        private readonly int $targetId,
    ) {
    }

    public function insert(\Modules\Asset\Domain\Entities\AssetUploadSession $session): \Modules\Asset\Domain\Entities\AssetUploadSession
    {
        return $this->inner->insert($session);
    }

    public function update(\Modules\Asset\Domain\Entities\AssetUploadSession $session): void
    {
        $this->inner->update($session);
    }

    public function updateWhenStatus(int $id, \Modules\Asset\Domain\Enums\UploadStatus $expected, \Modules\Asset\Domain\Entities\AssetUploadSession $next): bool
    {
        return $this->inner->updateWhenStatus($id, $expected, $next);
    }

    public function findById(int $id): ?\Modules\Asset\Domain\Entities\AssetUploadSession
    {
        return $this->inner->findById($id);
    }

    public function findByIdForOwner(int $id, int $userId): ?\Modules\Asset\Domain\Entities\AssetUploadSession
    {
        return $this->inner->findByIdForOwner($id, $userId);
    }

    public function findActiveByUser(int $userId): array
    {
        return $this->inner->findActiveByUser($userId);
    }

    public function purgeExpired(string $olderThanDatetime): int
    {
        return $this->inner->purgeExpired($olderThanDatetime);
    }

    public function findExpiredPreCompletion(string $cutoff): array
    {
        $candidates = $this->inner->findExpiredPreCompletion($cutoff);

        // The concurrent completion: the stored row advances to `uploaded`
        // right after the sweep selected it as a candidate.
        foreach ($candidates as $candidate) {
            if ((int) $candidate->id === $this->targetId) {
                $this->inner->update($candidate->withStatus(\Modules\Asset\Domain\Enums\UploadStatus::UPLOADED));
            }
        }

        return $candidates;
    }

    public function deleteOneIfStillExpired(int $id, string $cutoff): bool
    {
        return $this->inner->deleteOneIfStillExpired($id, $cutoff);
    }
}
