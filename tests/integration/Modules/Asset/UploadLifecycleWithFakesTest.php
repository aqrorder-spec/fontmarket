<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Application\Commands\RequestAssetDownload;
use Modules\Asset\Application\DTO\DownloadDecision;
use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\Events\AssetValidationPassed;
use Modules\Asset\Domain\Events\AssetUploaded;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\Services\NullEntitlementQuery;
use Tests\Support\Asset\FakeAssetRepository;
use Tests\Support\Asset\FakeAssetScanResultRepository;
use Tests\Support\Asset\FakeAssetVersionRepository;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Full upload lifecycle with repository FAKES + the real local storage
 * adapter + the real rule validator + the Noop scanner (STR-002..009
 * integration lane per CONVENTIONS.md):
 *   initiate -> complete (bytes staged + transport gate + version row)
 *   -> process (scan recorded -> content gate -> promotion to a NEW final
 *   key, session+version+asset rows ready) — plus the update flow proving
 *   a NEW version row with a NEW key, and the download-seam fail-closed
 *   posture.
 *
 * @covers STR-002 STR-004 STR-006 STR-007 STR-008
 */
final class UploadLifecycleWithFakesTest extends TestCase
{
    private const SFNT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private FakeUploadSessionRepository $sessions;

    private FakeAssetRepository $assets;

    private FakeAssetVersionRepository $versions;

    private FakeAssetScanResultRepository $scans;

    private LocalFilesystemAdapter $storage;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = sys_get_temp_dir() . '/fontmarket-lifecycle-' . bin2hex(random_bytes(4));

        $this->sessions = new FakeUploadSessionRepository();
        $this->assets   = new FakeAssetRepository();
        $this->versions = new FakeAssetVersionRepository();
        $this->scans    = new FakeAssetScanResultRepository();
        $this->storage  = new LocalFilesystemAdapter($this->baseDir);
        $this->outbox   = new SpyOutbox();
        $this->audit    = new SpyAuditWriter();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    public function testFullHappyPathPromotesAQuarantinedUploadToAReadyFinalKey(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        $sessionId = $this->initiate($actor, 'private-master');
        $this->writeTempFile(self::SFNT_BYTES, $tempPath);

        $complete = $this->completeCommand();
        $session = $complete->handle($actor, $sessionId, $tempPath);

        // Uploaded: session + version rows exist, bytes staged in quarantine.
        self::assertSame(UploadStatus::UPLOADED->value, $session->status->value);
        self::assertNotNull($session->versionId);
        self::assertNotNull($session->assetId);

        $version = $this->versions->findById((int) $session->versionId);
        self::assertNotNull($version);
        self::assertSame(UploadStatus::UPLOADED->value, $version->status->value);
        self::assertTrue($version->objectKey->isQuarantined(), 'Freshly received bytes sit in the quarantine root.');
        self::assertTrue($this->storage->exists($version->objectKey->value));

        // The upload event fired at the completion transaction point.
        self::assertContains('asset.uploaded', $this->outbox->eventNames());

        $process = $this->processCommand();
        $ready = $process->handle($actor, $sessionId);

        self::assertSame(UploadStatus::READY->value, $ready->status->value);

        $promoted = $this->versions->findById((int) $session->versionId);
        self::assertTrue($promoted->isReady());
        self::assertFalse($promoted->objectKey->isQuarantined());
        self::assertStringStartsWith('private-master/', $promoted->objectKey->value, 'Promoted keys land under the final class root (STR-001/STR-002).');
        self::assertSame('font/otf', $promoted->contentType);
        self::assertSame(hash('sha256', self::SFNT_BYTES), $promoted->checksumSha256);

        // STR-006: a passed scan result row exists for the version.
        self::assertTrue($this->scans->hasPassedScan((int) $session->versionId));

        // The promoted bytes exist under the final key. AST-DC-03(a): the
        // promotion now deletes the STAGED quarantine copy in the same step
        // (its only DB anchor is gone with the ready row) — successful
        // uploads stop leaking quarantine bytes forever.
        self::assertTrue($this->storage->exists($promoted->objectKey->value));
        self::assertSame(self::SFNT_BYTES, $this->storage->get($promoted->objectKey->value));
        self::assertFalse($this->storage->exists($version->objectKey->value), 'The staging copy is cleaned at promotion (AST-DC-03).');

        // Asset row now points at the ready version.
        $asset = $this->assets->findById((int) $session->assetId);
        self::assertSame((int) $session->versionId, $asset->currentVersionId);

        // Validation-passed event fired at the promotion transaction point.
        $events = array_map(static fn ($event) => $event->eventName(), $this->outbox->events);
        self::assertContains('asset.validation_passed', $events);

        $validationEvent = $this->outbox->events[1] ?? null;
        self::assertInstanceOf(AssetValidationPassed::class, $validationEvent);
        self::assertSame(
            ['asset_id' => $session->assetId, 'asset_version_id' => $session->versionId, 'product_id' => null],
            $validationEvent->payload(),
        );

        // Audit trail: upload + validation-passed recorded.
        self::assertContains('asset.uploaded', $this->audit->actions());
        self::assertContains('asset.validation_passed', $this->audit->actions());
    }

    /**
     * ADR-0023 fail-closed policy (owner requirement: never silently
     * skip scanning when the AV engine is unavailable): an unavailable
     * scanner THROWS; the session stays quarantined in the scanning
     * stage, the version is never ready, no passed scan row exists,
     * and promotion never happens. The upload is retriable later when
     * the engine returns — the state machine holds the quarantined
     * posture until then.
     */
    public function testUnavailableScannerLeavesTheUploadQuarantinedNeverReady(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        $sessionId = $this->initiate($actor, 'private-master');
        $this->writeTempFile(self::SFNT_BYTES, $tempPath);

        $complete = $this->completeCommand();
        $session = $complete->handle($actor, $sessionId, $tempPath);

        try {
            $this->processCommand(new \Tests\Support\Asset\UnavailableScannerFake())
                ->handle($actor, (int) $session->id);
            self::fail('An unavailable scanner must propagate — never a silent pass.');
        } catch (\Modules\Asset\Infrastructure\Adapters\Scanning\ScannerUnavailable) {
            // expected: the scan did not complete
        }

        // Quarantined posture: the session walked into the scanning
        // stage and stopped — never ready, never rejected.
        $stored = $this->sessions->findById((int) $session->id);
        self::assertSame(UploadStatus::SCANNING->value, $stored->status->value);

        $version = $this->versions->findById((int) $session->versionId);
        self::assertFalse($version->isReady());
        self::assertTrue($version->objectKey->isQuarantined(), 'bytes stay under the quarantine root');

        // No passed scan row exists -> promotion is impossible by the
        // STR-006 machine backstop (refuses promotion without a passed
        // scan record).
        self::assertFalse($this->scans->hasPassedScan((int) $session->versionId));
    }

    public function testUploadedEventPayloadCarriesAssetVersionAndNullableProduct(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        $sessionId = $this->initiate($actor, 'public', 'cover', productId: 11);
        $this->writeTempFile(self::SFNT_BYTES, $tempPath);

        $this->completeCommand()->handle($actor, $sessionId, $tempPath);

        $uploadEvent = $this->outbox->events[0] ?? null;
        self::assertInstanceOf(AssetUploaded::class, $uploadEvent);
        self::assertNotNull($uploadEvent->payload()['asset_version_id']);
        self::assertSame(11, $uploadEvent->payload()['product_id']);
    }

    public function testUpdateFlowAppendsANewVersionWithANewKey(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        // First upload.
        $session1 = $this->initiate($actor, 'private-master');
        $this->writeTempFile(self::SFNT_BYTES, $temp1);
        $this->completeCommand()->handle($actor, $session1, $temp1);
        $this->processCommand()->handle($actor, $session1);

        $firstVersion = $this->versions->findLatestByAssetId(1);
        $firstKey = $firstVersion->objectKey->value;

        // Update upload: a NEW session targeting the same asset.
        $session2 = $this->initiate($actor, 'private-master', assetId: 1);
        $this->writeTempFile(self::SFNT_BYTES . 'v2', $temp2);
        $this->completeCommand()->handle($actor, $session2, $temp2);
        $this->processCommand()->handle($actor, $session2);

        $secondVersion = $this->versions->findLatestByAssetId(1);

        self::assertSame(2, $secondVersion->versionNo, 'The update appends version #2 (STR-007).');
        self::assertNotSame($firstKey, $secondVersion->objectKey->value, 'The update gets a NEW key — the master key of past versions is never overwritten.');
        self::assertSame(2, count($this->versions->listByAssetId(1)), 'Both version rows persist for their transactions.');
        self::assertTrue($this->storage->exists($firstKey), 'The old key still resolves to the old bytes.');
        self::assertSame(self::SFNT_BYTES, $this->storage->get($firstKey));
    }

    public function testTransportFailureMarksTheSessionFailedAndThrows(): void
    {
        $actor = $this->actorContext(7, ['creator'], ['assets.upload']);

        $sessionId = $this->initiate($actor, 'private-master', declaredChecksum: str_repeat('0', 64));
        $this->writeTempFile(self::SFNT_BYTES, $tempPath);

        try {
            $this->completeCommand()->handle($actor, $sessionId, $tempPath);
            self::fail('A checksum mismatch must reject the upload.');
        } catch (\Modules\Asset\Domain\Exceptions\AssetRejected $exception) {
            self::assertStringContainsString('checksum', $exception->getMessage());
        }

        $session = $this->sessions->findById($sessionId);
        self::assertSame(UploadStatus::FAILED->value, $session->status->value);
        self::assertStringContainsString('checksum', (string) $session->outcomeReason);
        self::assertNull($session->versionId, 'No version row exists for a failed transport.');
        self::assertContains('asset.upload_failed', $this->audit->actions());
    }

    public function testDownloadSeamFailsClosedWithoutEntitlements(): void
    {
        $actor = $this->actorContext(8, ['buyer'], ['downloads.request']);

        // The denial path needs a READY version that EXISTS — a missing id
        // is AssetNotFound, a different seam (STR-002). Stage one final
        // version here (fixture row, mirrors the entitled variant below).
        $this->versions->withAssetOwners([1 => 8]);
        $staged = \Modules\Asset\Domain\Entities\AssetVersion::uploaded(
            1,
            1,
            \Modules\Asset\Domain\ValueObjects\ObjectKey::forStaging(\Common\Identity\OpaqueId::generate(), 'otf'),
            8,
            'local',
        );
        $ready = $staged->promoteKey(
            \Modules\Asset\Domain\ValueObjects\ObjectKey::forFinal(
                \Modules\Asset\Domain\Enums\AssetVisibility::PRIVATE_MASTER,
                \Common\Identity\OpaqueId::generate(),
                'otf',
            ),
            'font/otf',
            hash('sha256', self::SFNT_BYTES),
            strlen(self::SFNT_BYTES),
            null,
        );
        $stored = $this->versions->insert($ready);

        $command = new RequestAssetDownload(
            $this->versions,
            new NullEntitlementQuery(),
            $this->storage,
            $this->audit,
            new FixedClock(),
        );

        $this->expectException(\Modules\Asset\Domain\Exceptions\DownloadNotAuthorized::class);

        try {
            $command->handle($actor, (int) $stored->id);
        } finally {
            // STR-008: the denial is recorded BEFORE the exception surfaces.
            self::assertContains('asset.download_requested', $this->audit->actions());
        }
    }

    public function testDownloadSeamIssuesTemporaryAccessWhenEntitled(): void
    {
        $actor = $this->actorContext(8, ['buyer'], ['downloads.request']);

        $entitled = new class () implements EntitlementQueryInterface {
            public function authorizeDownload(int $userId, int $assetVersionId): DownloadDecision
            {
                return DownloadDecision::granted(42, 3);
            }
        };

        // A ready version with a final key (fixture row, not via commands).
        $this->versions->withAssetOwners([1 => 8]);
        $staged = \Modules\Asset\Domain\Entities\AssetVersion::uploaded(
            1,
            1,
            \Modules\Asset\Domain\ValueObjects\ObjectKey::forStaging(\Common\Identity\OpaqueId::generate(), 'otf'),
            8,
            'local',
        );
        $ready = $staged->promoteKey(
            \Modules\Asset\Domain\ValueObjects\ObjectKey::forFinal(
                \Modules\Asset\Domain\Enums\AssetVisibility::PRIVATE_MASTER,
                \Common\Identity\OpaqueId::generate(),
                'otf',
            ),
            'font/otf',
            hash('sha256', self::SFNT_BYTES),
            strlen(self::SFNT_BYTES),
            null,
        );
        $this->storage->put($ready->objectKey->value, self::SFNT_BYTES, 'font/otf');
        $stored = $this->versions->insert($ready);

        $command = new RequestAssetDownload(
            $this->versions,
            $entitled,
            $this->storage,
            $this->audit,
            new FixedClock('2026-12-18 12:00:00'),
        );

        $access = $command->handle($actor, (int) $stored->id);

        self::assertNull($access->url, 'Local dev posture: proxied access, no presigned URL.');
        self::assertSame(42, $access->entitlementId);
        self::assertSame('2026-12-18 12:05:00', $access->expiresAt, 'Short TTL (300s) per PRD §6.8.');
        self::assertContains('asset.download_requested', $this->audit->actions());
    }

    // ----------------------------------------------------------------
    // Command builders
    // ----------------------------------------------------------------

    private function initiateCommand(): InitiateUploadSession
    {
        return new InitiateUploadSession($this->sessions, new FixedClock());
    }

    private function completeCommand(): CompleteUploadSession
    {
        return new CompleteUploadSession(
            $this->sessions,
            $this->assets,
            $this->versions,
            $this->storage,
            new BasicAssetValidator(),
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    private function processCommand(?\Modules\Asset\Domain\Contracts\AssetScannerInterface $scanner = null): ProcessUploadSession
    {
        return new ProcessUploadSession(
            $this->sessions,
            $this->versions,
            $this->assets,
            $this->scans,
            $scanner ?? new NoopAssetScanner(),
            new BasicAssetValidator(),
            $this->storage,
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    private function initiate(
        \Common\Authorization\ActorContext $actor,
        string $finalClass,
        string $kind = 'font-file',
        ?int $assetId = null,
        ?int $productId = null,
        ?string $declaredChecksum = null,
    ): int {
        $session = $this->initiateCommand()->handle(
            $actor,
            finalClass: $finalClass,
            kind: $kind,
            extension: 'otf',
            declaredChecksum: $declaredChecksum,
            productId: $productId,
        );

        // Update flow: pin the target asset on the session row.
        if ($assetId !== null) {
            $session = new \Modules\Asset\Domain\Entities\AssetUploadSession(
                $session->id,
                $session->userId,
                $assetId,
                $session->finalClass,
                $session->kind,
                $session->stagingKey,
                $session->declaredSizeBytes,
                $session->declaredChecksum,
                $session->originalFilename,
                $session->productId,
                $session->status,
                $session->outcomeReason,
                $session->versionId,
                $session->expiresAt,
                $session->createdAt,
                $session->updatedAt,
            );
            $this->sessions->update($session);
        }

        return (int) $session->id;
    }

    private function writeTempFile(string $bytes, ?string &$path): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fm-upload-');
        file_put_contents($path, $bytes);
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}
