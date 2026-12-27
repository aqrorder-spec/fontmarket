<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Common\Authorization\ActorContext;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\IssueUploadCapability;
use Modules\Asset\Application\DTO\UploadCapability;
use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\Exceptions\AssetNotFound;
use Modules\Asset\Domain\Exceptions\InvalidUploadState;
use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3PresignedAdapterInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\TestCase;

/**
 * S3-M02 (work order §5; AST-S3-01/AST-S3-04): the presigned PUT
 * capability issuance — the ONE sanctioned presignUpload() wiring site.
 *
 * The capability is a short-TTL bearer credential bound to EXACTLY:
 *   - the session's SERVER-MINTED staging key (never a client path);
 *   - the PUT method (the adapter contract);
 *   - the octet-stream content-type contract;
 *   - an expiry capped by the session's own TTL window;
 * and it is issued ONLY to the owning creator while the session is still
 * pre-completion. The URL itself lives in the response only.
 *
 * @covers S3-M02
 */
final class IssueUploadCapabilityTest extends TestCase
{
    private FakeUploadSessionRepository $sessions;

    private PresigningStorageDouble $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = new FakeUploadSessionRepository();
        $this->storage  = new PresigningStorageDouble();
    }

    public function testCapabilityIsBoundToTheServerStagingKeyMethodAndTtl(): void
    {
        $actor   = $this->actor();
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        $capability = $this->issueCommand()->handle($actor, (int) $session->id);

        self::assertInstanceOf(UploadCapability::class, $capability);
        self::assertSame((int) $session->id, $capability->sessionId);
        self::assertSame('presigned', $capability->mode);

        // Bound to EXACTLY the session's server-minted staging key + the
        // octet-stream contract + a TTL capped by the capability ceiling.
        self::assertSame([$session->stagingKey->value, 'application/octet-stream', 900], $this->storage->presignUploadCalls[0] ?? null);
        self::assertSame('PUT', $capability->method);
        self::assertSame('https://storage.example/' . $session->stagingKey->value, $capability->url);
        self::assertSame(['Content-Type' => 'application/octet-stream'], $capability->requiredHeaders);
        self::assertNotSame('', $capability->expiresAt, 'The capability carries the presign expiry.');
        self::assertSame('SHA256', $capability->checksumAlgorithm);
        self::assertGreaterThan(0, $capability->maxBytes, 'The capability carries the size ceiling constraint.');
    }

    public function testTheCapabilityTtlIsCappedByTheSessionWindow(): void
    {
        $actor = $this->actor();

        // Session TTL 300s — shorter than the 900s capability ceiling.
        $session = $this->initiateCommand()->handle(
            $actor,
            'private-master',
            'font-file',
            'otf',
            sessionTtlSeconds: 300,
        );

        $this->issueCommand()->handle($actor, (int) $session->id);

        self::assertSame(
            [$session->stagingKey->value, 'application/octet-stream', 300],
            $this->storage->presignUploadCalls[0] ?? null,
            'The presigned TTL never outlives the session window (AST-S3-04).',
        );
    }

    public function testAForeignSessionResolvesTheSameNotFound(): void
    {
        $owner   = $this->actor(7);
        $session = $this->initiateCommand()->handle($owner, 'private-master', 'font-file', 'otf');

        $this->expectException(AssetNotFound::class);

        $this->issueCommand()->handle($this->actor(9), (int) $session->id);
    }

    public function testAnExpiredSessionNeverIssuesACapability(): void
    {
        $actor = $this->actor();

        // Initiated at 09:00 with the minimum TTL -> expired at 10:00.
        $session = $this->initiateCommand(new FixedClock('2026-12-18 09:00:00'))->handle(
            $actor,
            'private-master',
            'font-file',
            'otf',
            sessionTtlSeconds: 60,
        );

        $this->expectException(InvalidUploadState::class);
        $this->expectExceptionMessage('expired');

        $this->issueCommand()->handle($actor, (int) $session->id);
    }

    public function testACompletedSessionNeverIssuesACapability(): void
    {
        $actor   = $this->actor();
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        // Fixture: the session completed between initiation and issuance.
        $completed = $session->withProduced(assetId: 1, versionId: 1)->withStatus(UploadStatus::UPLOADED);
        $this->sessions->update($completed);

        $this->expectException(InvalidUploadState::class);
        $this->expectExceptionMessage('no longer active');

        $this->issueCommand()->handle($actor, (int) $session->id);
    }

    public function testANonPresigningAdapterYieldsNullForTheProxiedFallback(): void
    {
        $actor   = $this->actor();
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        $command = new IssueUploadCapability(
            $this->sessions,
            new LocalFilesystemAdapter(sys_get_temp_dir() . '/fm-cap-' . bin2hex(random_bytes(3))),
            new FixedClock(),
        );

        self::assertNull($command->handle($actor, (int) $session->id), 'Local/proxied posture: no presigned capability.');
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function initiateCommand(?FixedClock $clock = null): InitiateUploadSession
    {
        return new InitiateUploadSession($this->sessions, $clock ?? new FixedClock());
    }

    private function issueCommand(?FixedClock $clock = null): IssueUploadCapability
    {
        return new IssueUploadCapability($this->sessions, $this->storage, $clock ?? new FixedClock());
    }

    private function actor(int $userId = 7): ActorContext
    {
        return $this->actorContext($userId, ['creator'], ['assets.upload']);
    }
}

/**
 * Presigning adapter double: records presignUpload() binding args, answers
 * deterministic URL/headers shape (the real S3SigV4Adapter lanes test the
 * cryptographic signing separately).
 */
final class PresigningStorageDouble implements S3PresignedAdapterInterface
{
    /** @var list<array{0: string, 1: string, 2: int}> */
    public array $presignUploadCalls = [];

    public function bucketName(): string
    {
        return 'fake-presign-bucket';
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
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
    }

    public function localReadablePath(string $objectKey): string
    {
        return '';
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        // No-op double (capability lanes never stream).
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

    public function presignUpload(string $objectKey, string $contentType, int $ttlSeconds): array
    {
        $this->presignUploadCalls[] = [$objectKey, $contentType, $ttlSeconds];

        return [
            'url'              => 'https://storage.example/' . $objectKey,
            'expires_at'       => '2026-12-18 10:15:00',
            'required_headers' => ['Content-Type' => $contentType],
        ];
    }

    public function presignDownload(string $objectKey, int $ttlSeconds, ?array $responseOverrides = null): array
    {
        return ['url' => 'https://storage.example/' . $objectKey, 'expires_at' => '2026-12-18 10:15:00'];
    }
}
