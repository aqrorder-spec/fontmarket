<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Domain\Contracts\AssetScanResultRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetScanResult;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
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
 * AST-DC-03 / AST-DC-04 process-level lanes (Asset–S3 Distributed
 * Consistency audit, batch B) — the REAL S3SigV4Adapter over the scripted
 * transport drives the full upload machine so the object-hygiene contracts
 * are proven against the actual remote posture:
 *
 *   - a successful promotion DELETES the staged quarantine object in the
 *     same step (its only DB anchor is gone with the ready row);
 *   - a failed promotion DELETES the fresh final key it minted (the DB
 *     never claimed ready — STR-007 retry mints a new key anyway);
 *   - the scan's temp materialization is released in a finally (no
 *     /tmp/fm-s3-* leak per scan — the old leak).
 *
 * MOCK ONLY: the transport is scripted (request/response contracts); live
 * S3 verification is owner-side per docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers STR-002 STR-005 STR-007
 */
final class UploadObjectHygieneTest extends TestCase
{
    private const SFNT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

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

    public function testSuccessfulPromotionDeletesTheStagedQuarantineObject(): void
    {
        $actor  = $this->actorContext(7, ['creator'], ['assets.upload']);
        $staged = $this->stageUploadedSession($actor);

        // The remote script (the S3-M03 conversation): the HEAD-first
        // bounded size gate, the ONE streamed materialization (the scanner
        // AND the validator read the SAME local file — the second
        // whole-body GET is gone), the promotion COPY (PUT), and the
        // post-commit staging DELETE.
        $this->transport->queueResponse(200, '', ['content-length' => (string) strlen(self::SFNT_BYTES)]); // HEAD: the size gate
        $this->transport->queueResponse(200, self::SFNT_BYTES); // the ONE streamed materialization
        $this->transport->queueResponse(200, '');               // copy -> final
        $this->transport->queueResponse(204, '');               // staging delete

        $process = $this->processCommand(new FakeAssetScanResultRepository());
        $ready   = $process->handle($actor, (int) $staged->id);

        self::assertSame('ready', $ready->status->value);

        $methods = array_map(
            static fn (array $request): string => $request['method'],
            $this->transport->requests(),
        );

        // PUT = completion staging; HEAD = the bounded size gate; GET = the
        // ONE streamed materialization (scan + validator share it);
        // PUT = promotion copy; DELETE = post-commit staging cleanup.
        self::assertSame(['PUT', 'HEAD', 'GET', 'PUT', 'DELETE'], $methods, 'The full remote conversation.');

        // S3-M03: the single GET ran on the STREAMING transport lane — the
        // old conversation's second whole-body GET (the validator read)
        // no longer exists.
        self::assertSame(1, $this->transport->streamCalls, 'Exactly ONE streamed materialization served the whole processing tail.');
        self::assertTrue($this->transport->requests()[2]['streamed'], 'The materialization GET went through the streaming seam (AST-S3-05).');

        $deleteUrl = $this->transport->url($this->transport->callCount() - 1);

        self::assertStringContainsString(
            $staged->stagingKey->value,
            $deleteUrl,
            'The post-promotion cleanup deletes the STAGED quarantine key (AST-DC-03a).',
        );

        self::assertSame([], $this->newTempLeaks(), 'The scan temp materialization was released (AST-DC-04).');
    }

    public function testFailedPromotionDeletesTheFreshFinalKeyItMinted(): void
    {
        $actor  = $this->actorContext(7, ['creator'], ['assets.upload']);
        $staged = $this->stageUploadedSession($actor);

        // The STR-006 machine backstop refuses the promotion (no passed
        // scan record) AFTER the copy already moved bytes to the fresh
        // final key — the failure path must delete that orphaned key.
        $scans = new NoPassedScanRepository();

        $this->transport->queueResponse(200, '', ['content-length' => (string) strlen(self::SFNT_BYTES)]); // HEAD: the size gate
        $this->transport->queueResponse(200, self::SFNT_BYTES); // the ONE streamed materialization
        $this->transport->queueResponse(200, '');               // copy -> fresh final key
        $this->transport->queueResponse(204, '');               // orphaned final-key delete

        $process = $this->processCommand($scans);

        try {
            $process->handle($actor, (int) $staged->id);
            self::fail('The STR-006 backstop must refuse the promotion.');
        } catch (\RuntimeException $refused) {
            self::assertStringContainsString('Refusing promotion: no passed inspection record', $refused->getMessage());
        }

        $methods = array_map(
            static fn (array $request): string => $request['method'],
            $this->transport->requests(),
        );

        // PUT = completion staging; HEAD = the bounded size gate; GET = the
        // ONE streamed materialization; PUT = promotion copy; DELETE = the
        // orphaned FRESH FINAL key.
        self::assertSame(['PUT', 'HEAD', 'GET', 'PUT', 'DELETE'], $methods, 'Copy first, then the fresh final key is cleaned on the refusal.');

        $deleteUrl = $this->transport->url($this->transport->callCount() - 1);

        self::assertStringContainsString('private-master/', $deleteUrl, 'The deleted orphan is the FRESH FINAL key minted by this attempt.');
        self::assertStringNotContainsString(
            $staged->stagingKey->value,
            $deleteUrl,
            'The staging key is NOT deleted on the failed path (it stays retry material).',
        );

        self::assertSame([], $this->newTempLeaks(), 'The scan temp materialization was released even on the failed path (AST-DC-04).');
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
        $session  = $initiate->handle($actor, 'private-master', 'font-file', 'otf');

        // The completion stages the bytes REMOTELY (S3 put).
        $this->transport->queueResponse(200, '');

        $path = tempnam(sys_get_temp_dir(), 'fm-hygiene-');
        file_put_contents((string) $path, self::SFNT_BYTES);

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

    /**
     * New /tmp/fm-s3-* materializations left behind by THIS test run (the
     * leak detector; robust against leftovers from other lanes).
     *
     * @return list<string>
     */
    private function newTempLeaks(): array
    {
        $leaks = glob(sys_get_temp_dir() . '/fm-s3-*') ?: [];

        // The hygiene temp fixtures use a different prefix — only the
        // ADAPTER's materializations count as leaks.
        return array_values(array_filter(
            $leaks,
            static fn (string $path): bool => str_starts_with(basename($path), 'fm-s3-'),
        ));
    }
}

/**
 * Scan-result repository whose hasPassedScan answer is NO — the STR-006
 * machine backstop injection for the failed-promotion lane (the passed
 * verdict never lands, so the promotion refuses AFTER the copy).
 */
final class NoPassedScanRepository implements AssetScanResultRepositoryInterface
{
    public function insert(AssetScanResult $result): AssetScanResult
    {
        return $result;
    }

    public function findLatestByVersionId(int $assetVersionId): ?AssetScanResult
    {
        return null;
    }

    public function hasPassedScan(int $assetVersionId): bool
    {
        return false;
    }
}
