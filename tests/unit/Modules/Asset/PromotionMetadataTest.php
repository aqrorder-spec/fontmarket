<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Domain\Contracts\AssetScanResultRepositoryInterface;
use Modules\Asset\Config\AssetRules;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Tests\Support\Asset\FakeAssetRepository;
use Tests\Support\Asset\FakeAssetScanResultRepository;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Asset\S3FakeTransport;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * S3-M04 (work order §5; AST-S3-02) process-level lanes — the REAL
 * S3SigV4Adapter over the scripted transport drives the full upload
 * machine so the metadata-aware promotion contract is proven against the
 * actual remote posture:
 *
 *   - the promotion COPY carries x-amz-metadata-directive: REPLACE plus
 *     the validated MIME, the safe disposition, and the cache policy;
 *   - the ready version row's content type and the object's stamped
 *     content type are the SAME fact (the DB/S3 metadata divergence is
 *     closed at the seam — the AST-S3-02 net effect inverted);
 *   - a copy failure NEVER marks the session ready, and the retry mints
 *     a FRESH final key carrying the same metadata (idempotent, no
 *     mutable conflicts, STR-007 intact).
 *
 * MOCK ONLY: the transport is scripted (request/response contracts);
 * live S3 verification is owner-side per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers AST-S3-02 STR-002 STR-006 STR-007
 */
final class PromotionMetadataTest extends TestCase
{
    /** WOFF2 signature (AssetRules::FORMATS 'woff2' => magic 774F3232) + payload. */
    private const WOFF2_BYTES = "wOF2\x00\x00\x00\x01\x00\x00\x00@\x00\x00\x00\x10\x00\x01\x00\x00\x00\x00\x00P\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x004\x00\x00\x004"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private S3FakeTransport $transport;

    private S3SigV4Adapter $storage;

    private FakeUploadSessionRepository $sessions;

    private FakeAssetRepository $assets;

    private FakeAssetVersionRepository $versions;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new S3FakeTransport();
        $this->storage   = new S3SigV4Adapter(
            'example-bucket',
            'us-east-1',
            new S3SigV4Signer('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1'),
            $this->transport,
        );
        $this->sessions = new FakeUploadSessionRepository();
        $this->assets   = new FakeAssetRepository();
        $this->versions = new FakeAssetVersionRepository();
        $this->outbox   = new SpyOutbox();
        $this->audit    = new SpyAuditWriter();
    }

    public function testThePromotionStampsTheValidatedMetadataAndTheRowAgrees(): void
    {
        $actor  = $this->actorContext(7, ['creator'], ['assets.upload']);
        $staged = $this->stageUploadedSession($actor);

        $this->transport->queueResponse(200, '', ['content-length' => (string) strlen(self::WOFF2_BYTES)]); // HEAD: the size gate
        $this->transport->queueResponse(200, self::WOFF2_BYTES); // the ONE streamed materialization
        $this->transport->queueResponse(200, '');               // copy -> final
        $this->transport->queueResponse(204, '');               // staging delete

        $process = $this->processCommand(new FakeAssetScanResultRepository());
        $ready   = $process->handle($actor, (int) $staged->id);

        self::assertSame('ready', $ready->status->value);

        $methods = array_map(
            static fn (array $request): string => $request['method'],
            $this->transport->requests(),
        );

        // The S3-M03 remote conversation is UNCHANGED by the metadata batch.
        self::assertSame(['PUT', 'HEAD', 'GET', 'PUT', 'DELETE'], $methods);

        $copy = $this->transport->requests()[3];

        // T-S3-012: the promotion copy REPLACES the staging metadata.
        self::assertSame('REPLACE', $copy['headers']['x-amz-metadata-directive'] ?? null);

        // T-S3-013: the validated WOFF2 MIME rides the promotion — the
        // staging octet-stream is not what the final object serves.
        self::assertSame('font/woff2', $copy['headers']['content-type'] ?? null);
        self::assertSame(AssetRules::FINAL_OBJECT_DISPOSITION, $copy['headers']['content-disposition'] ?? null);
        self::assertSame(AssetRules::FINAL_OBJECT_CACHE_CONTROL, $copy['headers']['cache-control'] ?? null);
        self::assertStringContainsString(
            $staged->stagingKey->value,
            (string) ($copy['headers']['x-amz-copy-source'] ?? ''),
            'The copy source is the quarantined staging key.',
        );

        // AST-S3-02 closed: the authoritative DB row's content type and
        // the object's stamped content type are the SAME fact.
        $version = $this->versions->findById((int) $ready->versionId);

        self::assertSame('font/woff2', $version?->contentType);
        self::assertSame(
            $copy['headers']['content-type'],
            $version?->contentType,
            'DB/S3 metadata agreement: the row and the object serve the same validated MIME.',
        );
    }

    public function testACopyFailureNeverMarksReadyAndTheRetryMintsAFreshKeyWithTheSameMetadata(): void
    {
        $actor  = $this->actorContext(7, ['creator'], ['assets.upload']);
        $staged = $this->stageUploadedSession($actor);

        // Attempt 1: the promotion copy answers 500 — the copy fails
        // BEFORE the ready transaction, so nothing is marked ready.
        $this->transport->queueResponse(200, '', ['content-length' => (string) strlen(self::WOFF2_BYTES)]); // HEAD: the size gate
        $this->transport->queueResponse(200, self::WOFF2_BYTES); // the ONE streamed materialization
        $this->transport->queueResponse(500, '');               // copy -> 500

        $process = $this->processCommand(new FakeAssetScanResultRepository());

        try {
            $process->handle($actor, (int) $staged->id);
            self::fail('The failed promotion copy must fail closed.');
        } catch (StorageAdapterException $refused) {
            self::assertStringContainsString('S3 answered HTTP 500', $refused->getMessage());
        }

        $afterFailure = $this->sessions->findByIdForOwner((int) $staged->id, (int) $actor->userId);

        self::assertSame('validated', $afterFailure?->status->value, 'A failed copy leaves the session retryable, NEVER ready.');

        // Attempt 2 (the retry): re-enters at validated — ONE materialization,
        // a FRESH final key, the SAME REPLACE metadata, ready.
        $this->transport->queueResponse(200, '', ['content-length' => (string) strlen(self::WOFF2_BYTES)]); // HEAD: the size gate
        $this->transport->queueResponse(200, self::WOFF2_BYTES); // the ONE streamed materialization
        $this->transport->queueResponse(200, '');               // copy -> fresh final key
        $this->transport->queueResponse(204, '');               // staging delete

        $ready = $process->handle($actor, (int) $staged->id);

        self::assertSame('ready', $ready->status->value);

        $requests = $this->transport->requests();

        $methods = array_map(
            static fn (array $request): string => $request['method'],
            $requests,
        );

        // Staging PUT, then attempt 1 (HEAD/GET/failed PUT), then the
        // retry's validated re-entry (HEAD/GET) + promotion PUT + DELETE.
        self::assertSame(
            ['PUT', 'HEAD', 'GET', 'PUT', 'HEAD', 'GET', 'PUT', 'DELETE'],
            $methods,
            'The retry re-enters at validated, promotes, and cleans.',
        );

        self::assertNotSame(
            $requests[3]['url'],
            $requests[6]['url'],
            'The retry minted a FRESH final key — no mutable conflicts (STR-007).',
        );

        $retryCopy = $requests[6];

        self::assertSame('REPLACE', $retryCopy['headers']['x-amz-metadata-directive'] ?? null);
        self::assertSame('font/woff2', $retryCopy['headers']['content-type'] ?? null, 'The retry stamps the same validated metadata.');
        self::assertSame(AssetRules::FINAL_OBJECT_DISPOSITION, $retryCopy['headers']['content-disposition'] ?? null);
        self::assertSame(AssetRules::FINAL_OBJECT_CACHE_CONTROL, $retryCopy['headers']['cache-control'] ?? null);

        $version = $this->versions->findById((int) $ready->versionId);

        self::assertSame('font/woff2', $version?->contentType, 'The single version row carries the validated MIME after the retry.');
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * Drive a session to `uploaded` (fake repos; the bytes live only in
     * the scripted remote — the fake repos never touch real storage).
     */
    private function stageUploadedSession(\Common\Authorization\ActorContext $actor): \Modules\Asset\Domain\Entities\AssetUploadSession
    {
        $initiate = new InitiateUploadSession($this->sessions, new FixedClock('2026-12-18 10:00:00'));
        $session  = $initiate->handle($actor, 'private-master', 'font-file', 'woff2');

        // The completion stages the bytes REMOTELY (S3 put).
        $this->transport->queueResponse(200, '');

        $path = tempnam(sys_get_temp_dir(), 'fm-promometa-');
        file_put_contents((string) $path, self::WOFF2_BYTES);

        $complete = new CompleteUploadSession(
            $this->sessions,
            $this->assets,
            $this->versions,
            $this->storage,
            new BasicAssetValidator(),
            $this->outbox,
            $this->audit,
            new FixedClock('2026-12-18 10:00:30'),
        );

        $session = $complete->handle($actor, (int) $session->id, (string) $path);
        @unlink((string) $path);

        return $session;
    }

    private function processCommand(AssetScanResultRepositoryInterface $scans): ProcessUploadSession
    {
        return new ProcessUploadSession(
            $this->sessions,
            $this->versions,
            $this->assets,
            $scans,
            new NoopAssetScanner(),
            new BasicAssetValidator(),
            $this->storage,
            $this->outbox,
            $this->audit,
            new FixedClock('2026-12-18 10:01:00'),
        );
    }
}
