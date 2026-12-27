<?php

declare(strict_types=1);

namespace Tests\Characterization;

use Common\Authorization\Permissions;
use CodeIgniter\Test\DatabaseTestTrait;
use Common\Identity\OpaqueId;
use Common\State\InvalidTransitionException;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Application\Commands\PurgeExpiredUploadSessions;
use Modules\Asset\Application\DTO\TemporaryAccess;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Enums\AssetVisibility;
use Modules\Asset\Domain\Exceptions\AssetRejected;
use Modules\Asset\Domain\Exceptions\InvalidUploadState;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\DatabaseProvider;
use Modules\Delivery\Application\Commands\RedeemGrant;
use Modules\Delivery\Application\Commands\RequestDownload;
use Modules\Delivery\Application\Queries\EntitlementAuthorizationQuery;
use Modules\Delivery\Domain\Exceptions\DownloadNotAuthorized;
use Modules\Delivery\Infrastructure\Models\DownloadEventModel;
use Modules\Delivery\Infrastructure\Models\DownloadGrantModel;
use Modules\Delivery\Infrastructure\Repositories\DatabaseDownloadEventRepository;
use Modules\Delivery\Infrastructure\Repositories\DatabaseDownloadGrantRepository;
use Tests\Support\Asset\FakeRejectingScanner;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\Delivery\FakeLicenseEntitlementQuery;
use Tests\Support\Delivery\FakeStorageAdapter;
use Tests\Support\Delivery\FixedDeliveryPolicy;
use Tests\Support\TestCase;

/**
 * S3-M01 CONTRACT FREEZE (ASSET-S3 Batch A, work order §5 S3-M01; plan
 * docs/plans/2026-12-27-asset-s3-m01-contract-freeze.md): characterization
 * lanes over the UNCHANGED implementation — the invariant net that any
 * direct-migration change (S3-M02+) must land WITHOUT breaking.
 *
 * Lane map (the plan's CF-01..CF-10 + two guard lanes):
 *   CF-01 lifecycle walk — every intermediate status + the final-key root
 *        + asset_versions row facts (checksum/size/contentType/bucket);
 *   CF-02 transport mismatch — AssetRejected::atTransport, session failed,
 *        outcome_reason recorded, NO version row;
 *   CF-03 expired refusal — InvalidUploadState::sessionExpired, row untouched;
 *   CF-04 scan-before-ready — a rejecting scanner never publishes (STR-006);
 *   CF-05 ready immutability — re-process is the idempotent no-op; the
 *        update flow appends version_no+1 under a DIFFERENT final key;
 *   CF-06 entitlement-before-signing — denial recorded BEFORE the throw;
 *   CF-07 grant redaction — the issued row carries mode+expiry, never a
 *        URL-shaped value in ANY column (AST-DC-07);
 *   CF-08 redemption atomicity — exactly ONE redemption event, the second
 *        attempt is the typed transition failure;
 *   CF-09 purge idempotency + the complete-vs-purge race resolved in the
 *        WHERE clause (AST-DC-01);
 *   CF-10 visibility roots — final class prefixes + the quarantine root is
 *        never creator-supplied.
 *   GUARD-A presignUpload() stays unwired in production code (S3-M01 is
 *        freeze-only; the wiring is S3-M02's scope);
 *   GUARD-B the ASSET-S3 audit books stay consistent (work order filed,
 *        nine findings, zero-drift disposition).
 *
 * Venue: the SQLite feature lane, REAL commands over the REAL module
 * repositories (the FM-ST-15 staging precedent); scanner/storage/policy
 * seams are doubled exactly where the scenario demands it.
 *
 * @covers S3-M01
 */
final class AssetS3ContractFreezeTest extends TestCase
{
    use DatabaseTestTrait;

    /** Tables are staged explicitly (DeliveryTestDatabase mirrors the
     *  production migration order incl. the FK parents). */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const CREATOR     = 7;
    private const BUYER_A     = 9;
    private const ENTITLEMENT = 4242;

    private const SFNT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private LocalFilesystemAdapter $storage;

    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryTestDatabase::stageAll([self::CREATOR, self::BUYER_A]);

        // The Delivery denial arm records through the real cross-module
        // analytics recorder — the table must exist in this lane
        // (DownloadAccessTest precedent, guarded once-create).
        if (! \Tests\Support\Table::exists('analytics_events')) {
            (new CreateAnalyticsTables())->up();
        }

        // One shared adapter/base dir so completion, processing and the
        // purge sweep address the SAME staged bytes.
        $this->baseDir = sys_get_temp_dir() . '/fontmarket-s3m01-' . bin2hex(random_bytes(3));
        $this->storage = new LocalFilesystemAdapter($this->baseDir);
    }

    protected function tearDown(): void
    {
        DeliveryTestDatabase::regressAll();
        \Tests\Support\Table::clear('analytics_events');

        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // CF-01 — the upload session lifecycle walk (invariant net)
    // ----------------------------------------------------------------

    public function testCf01LifecycleWalkFreezesTheSessionAndVersionContract(): void
    {
        $actor   = $this->actorContext(self::CREATOR, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');

        // initiated: server-minted quarantine staging key, TTL future.
        $row = $this->sessionRow((int) $session->id);
        self::assertSame('initiated', (string) $row['status']);
        self::assertStringStartsWith('quarantine-staging/', (string) $row['staging_key'], 'Fresh sessions carry a server-generated quarantine key (STR-002).');
        self::assertGreaterThan('2026-12-18 10:00:00', (string) $row['expires_at'], 'The TTL window is open at initiation.');

        // complete (staged bytes) -> uploading -> uploaded: version row exists,
        // bytes sit in quarantine, bucket label recorded.
        $this->writeTempFile(self::SFNT_BYTES, $tempPath);
        $completed = $this->completeCommand()->handle($actor, (int) $session->id, $tempPath);
        self::assertSame('uploaded', $completed->status->value);

        $row     = $this->sessionRow((int) $session->id);
        $version = $this->versionRow((int) $row['asset_version_id']);
        self::assertSame('uploaded', (string) $row['status']);
        self::assertNotNull($row['asset_version_id'], 'The completion anchors the produced version.');
        self::assertSame('uploaded', (string) $version['status']);
        self::assertStringStartsWith('quarantine-staging/', (string) $version['object_key'], 'Pre-inspection bytes sit in quarantine (STR-002/STR-006).');
        self::assertSame('local', (string) $version['storage_bucket'], 'The version row records the storage bucket label.');
        self::assertTrue($this->storage->exists((string) $version['object_key']));

        // process -> scanning -> validated -> ready: final-key root + the
        // validator-measured facts land on the version row.
        $ready = $this->processCommand()->handle($actor, (int) $session->id);
        self::assertSame('ready', $ready->status->value);

        $row     = $this->sessionRow((int) $session->id);
        $version = $this->versionRow((int) $row['asset_version_id']);
        self::assertSame('ready', (string) $row['status']);
        self::assertSame('ready', (string) $version['status']);
        self::assertSame(1, (int) $version['version_no']);
        self::assertStringStartsWith('private-master/', (string) $version['object_key'], 'Promoted keys land under the final class root (STR-001/STR-002).');
        self::assertStringStartsNotWith('quarantine-staging/', (string) $version['object_key']);
        self::assertSame(hash('sha256', self::SFNT_BYTES), (string) $version['checksum_sha256'], 'The checksum is the measured sha256 of the accepted bytes.');
        self::assertSame(strlen(self::SFNT_BYTES), (int) $version['size_bytes']);
        self::assertSame('font/otf', (string) $version['content_type']);
        self::assertSame('local', (string) $version['storage_bucket']);
        self::assertTrue($this->storage->exists((string) $version['object_key']), 'The promoted bytes exist under the final key.');

        // The asset row points at the ready version (no promotion without scan).
        $asset = db()->table('assets')->where('id', (int) $row['asset_id'])->get()->getRowArray();
        self::assertSame((int) $version['id'], (int) $asset['current_version_id']);
        self::assertSame(1, db()->table('asset_scan_results')->where('asset_version_id', (int) $version['id'])->where('verdict', 'passed')->countAllResults(), 'The ready transition is backed by a passed scan row (STR-006).');
    }

    // ----------------------------------------------------------------
    // CF-02 — checksum mismatch fails closed
    // ----------------------------------------------------------------

    public function testCf02TransportMismatchFailsClosedWithNoVersionRow(): void
    {
        $actor   = $this->actorContext(self::CREATOR, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle(
            $actor,
            'private-master',
            'font-file',
            'otf',
            declaredChecksum: str_repeat('0', 64),
        );
        $this->writeTempFile(self::SFNT_BYTES, $tempPath);

        try {
            $this->completeCommand()->handle($actor, (int) $session->id, $tempPath);
            self::fail('A checksum mismatch must reject the upload (AssetRejected::atTransport).');
        } catch (AssetRejected $rejected) {
            self::assertStringContainsString('checksum', $rejected->getMessage());
        }

        $row = $this->sessionRow((int) $session->id);
        self::assertSame('failed', (string) $row['status'], 'The failed path is terminal and recorded (uploading -> failed).');
        self::assertStringContainsString('checksum', (string) $row['outcome_reason']);
        self::assertNull($row['asset_version_id'], 'The bytes were never accepted: no version row exists.');
        self::assertSame(0, db()->table('asset_versions')->countAllResults(), 'No version row exists for a failed transport.');
    }

    // ----------------------------------------------------------------
    // CF-03 — expired session refusal (AST-DC-08)
    // ----------------------------------------------------------------

    public function testCf03ExpiredSessionRefusalLeavesTheRowUntouched(): void
    {
        $actor = $this->actorContext(self::CREATOR, ['creator'], ['assets.upload']);

        // Initiated at 10:00 with the minimum TTL (60s) -> expires 10:01.
        $session = $this->initiateCommand(new FixedClock('2026-12-18 10:00:00'))->handle(
            $actor,
            'private-master',
            'font-file',
            'otf',
            sessionTtlSeconds: 60,
        );
        $this->writeTempFile(self::SFNT_BYTES, $tempPath);

        try {
            $this->completeCommand(new FixedClock('2026-12-18 10:05:00'))->handle($actor, (int) $session->id, $tempPath);
            self::fail('An expired session must refuse completion (InvalidUploadState::sessionExpired).');
        } catch (InvalidUploadState $refused) {
            self::assertStringContainsString('expired', $refused->getMessage());
        }

        $row = $this->sessionRow((int) $session->id);
        self::assertSame('initiated', (string) $row['status'], 'A refusal never mutates the row — expired rows are purge material.');
        self::assertNull($row['outcome_reason']);
        self::assertNull($row['asset_version_id']);
        self::assertSame(0, db()->table('asset_versions')->countAllResults());
    }

    // ----------------------------------------------------------------
    // CF-04 — scan-before-ready (STR-006)
    // ----------------------------------------------------------------

    public function testCf04RejectingScannerNeverPublishes(): void
    {
        $actor   = $this->actorContext(self::CREATOR, ['creator'], ['assets.upload']);
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');
        $this->writeTempFile(self::SFNT_BYTES, $tempPath);
        $this->completeCommand()->handle($actor, (int) $session->id, $tempPath);

        $versionId = (int) $this->sessionRow((int) $session->id)['asset_version_id'];

        try {
            $this->processCommand(new FakeRejectingScanner())->handle($actor, (int) $session->id);
            self::fail('A rejecting scanner must refuse promotion (AssetRejected::atScan).');
        } catch (AssetRejected $rejected) {
            self::assertStringContainsString('signature', $rejected->getMessage());
        }

        // The machine's own fail path: scanning -> rejected, sealed in
        // quarantine, never ready — the hasPassedScan backstop holds.
        $row     = $this->sessionRow((int) $session->id);
        $version = $this->versionRow($versionId);

        self::assertSame('rejected', (string) $row['status']);
        self::assertSame('rejected', (string) $version['status'], 'A rejected version can never be ready (STR-006).');
        self::assertStringStartsWith('quarantine-staging/', (string) $version['object_key'], 'Rejected bytes stay sealed in quarantine.');

        $scan = db()->table('asset_scan_results')->where('asset_version_id', $versionId)->limit(1)->get()->getRowArray();
        self::assertNotNull($scan, 'The rejection is recorded as inspection evidence.');
        self::assertSame('rejected', (string) $scan['verdict']);
        self::assertSame('fake-rejecting', (string) $scan['scanner']);
        self::assertFalse(DatabaseProvider::assetScanResultRepository()->hasPassedScan($versionId), 'No passed scan row exists for the rejected version.');

        $asset = db()->table('assets')->where('id', (int) $row['asset_id'])->get()->getRowArray();
        self::assertNull($asset['current_version_id'], 'The asset never points at a rejected version.');
    }

    // ----------------------------------------------------------------
    // CF-05 — ready immutability + the append-only update flow
    // ----------------------------------------------------------------

    public function testCf05ReadyKeyIsImmutableAndUpdatesAppendNewVersions(): void
    {
        $actor     = $this->actorContext(self::CREATOR, ['creator'], ['assets.upload']);
        $sessionId = $this->completeAndProcess($actor, self::SFNT_BYTES);

        $row      = $this->sessionRow($sessionId);
        $version  = $this->versionRow((int) $row['asset_version_id']);
        $firstKey = (string) $version['object_key'];
        $scanRows = db()->table('asset_scan_results')->countAllResults();

        // Re-processing a ready session is the idempotent no-op tail.
        $this->processCommand()->handle($actor, $sessionId);

        $row   = $this->sessionRow($sessionId);
        $again = $this->versionRow((int) $row['asset_version_id']);
        self::assertSame('ready', (string) $row['status']);
        self::assertSame($firstKey, (string) $again['object_key'], 'A ready version locator is frozen (STR-007).');
        self::assertSame($scanRows, db()->table('asset_scan_results')->countAllResults(), 'A ready session must not be re-scanned.');

        // The update flow: a NEW session pinned to the same asset appends
        // version_no+1 under a DIFFERENT final key; the old bytes survive.
        $session2 = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');
        db()->table('asset_upload_sessions')->where('id', (int) $session2->id)->update(['asset_id' => (int) $row['asset_id']]);

        $this->writeTempFile(self::SFNT_BYTES . 'v2', $tempPath);
        $this->completeCommand()->handle($actor, (int) $session2->id, $tempPath);
        $this->processCommand()->handle($actor, (int) $session2->id);

        $latest = db()->table('asset_versions')
            ->where('asset_id', (int) $row['asset_id'])
            ->orderBy('version_no', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertSame(2, (int) $latest['version_no'], 'The update appends version #2 (STR-007).');
        self::assertNotSame($firstKey, (string) $latest['object_key'], 'The update gets a NEW key — a past master key is never overwritten.');
        self::assertTrue($this->storage->exists($firstKey), 'The old key still resolves to the old bytes.');
        self::assertSame(self::SFNT_BYTES, $this->storage->get($firstKey));
    }

    // ----------------------------------------------------------------
    // CF-06 — entitlement-before-signing (denial recorded first)
    // ----------------------------------------------------------------

    public function testCf06NoEntitlementMeansNoUrlAndTheDenialIsRecordedFirst(): void
    {
        $actor = $this->actorContext(self::BUYER_A, ['buyer'], [Permissions::DOWNLOADS_REQUEST]);

        try {
            $this->requestDownload(new FakeLicenseEntitlementQuery())->handle($actor, self::ENTITLEMENT);
            self::fail('A request without entitlement must throw DownloadNotAuthorized.');
        } catch (DownloadNotAuthorized) {
            // expected — recorded BEFORE the throw (STR-008).
        }

        $denied = db()->table('download_events')
            ->where('result', 'denied')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertNotNull($denied, 'The denial is recorded in download_events before the exception surfaces.');
        self::assertSame('no_entitlement', (string) $denied['reason']);
        self::assertSame(self::BUYER_A, (int) $denied['buyer_id']);
        self::assertSame(0, db()->table('download_grants')->countAllResults(), 'No grant is issued for a denied request.');
    }

    // ----------------------------------------------------------------
    // CF-07 — grant redaction (AST-DC-07)
    // ----------------------------------------------------------------

    public function testCf07IssuedGrantCarriesNoUrlShapedValueInAnyColumn(): void
    {
        $versionId = DeliveryTestDatabase::assetVersion(self::CREATOR);
        DeliveryTestDatabase::ensureEntitlement(self::ENTITLEMENT, self::BUYER_A, $versionId);

        $entitlements = new FakeLicenseEntitlementQuery();
        $entitlements->addRow([
            'id'               => self::ENTITLEMENT,
            'buyer_id'         => self::BUYER_A,
            'status'           => 'active',
            'asset_version_id' => $versionId,
            'order_number'     => 'FM-S3M01Char000000001',
            'price_minor'      => 1000,
        ]);

        $access = $this->requestDownload($entitlements)
            ->handle($this->actorContext(self::BUYER_A, ['buyer'], [Permissions::DOWNLOADS_REQUEST]), self::ENTITLEMENT);

        self::assertInstanceOf(TemporaryAccess::class, $access);
        self::assertNull($access->url, 'Local/proxied posture: no presigned URL is handed out.');
        self::assertSame('2026-12-18 10:05:00', $access->expiresAt, 'The short TTL (300s) is carried on the access.');

        $grant = db()->table('download_grants')
            ->where('entitlement_id', self::ENTITLEMENT)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertNotNull($grant, 'The issued grant row exists.');
        self::assertSame('proxied', (string) $grant['delivery_mode'], 'The grant row carries the delivery mode.');
        self::assertNotSame('', (string) $grant['expires_at'], 'The grant row carries the expiry.');
        self::assertNull($grant['url'], 'The presigned URL is never persisted (AST-DC-07).');

        // No column of the issued row may carry a URL-shaped value.
        foreach ($grant as $column => $value) {
            self::assertDoesNotMatchRegularExpression(
                '/https?:|X-Amz-|%2F|Signature=/i',
                (string) $value,
                sprintf('Column %s must never carry a URL-shaped value (AST-DC-07).', $column),
            );
        }
    }

    // ----------------------------------------------------------------
    // CF-08 — redemption atomicity (DEL-001)
    // ----------------------------------------------------------------

    public function testCf08GrantRedemptionIsAtomicExactlyOneRedemptionEvent(): void
    {
        $versionId = DeliveryTestDatabase::assetVersion(self::CREATOR);
        $grantRef  = DeliveryTestDatabase::grant(self::ENTITLEMENT, self::BUYER_A, $versionId);

        $actor  = $this->actorContext(self::BUYER_A, ['buyer'], [Permissions::DOWNLOADS_REQUEST]);
        $redeem = $this->redeemGrant();

        $first = $redeem->handle($actor, $grantRef);
        self::assertSame('private/delivery-grant-00000001.otf', $first->objectKey, 'The object key stays server-held on the grant row.');

        $status = db()->table('download_grants')->select('status')->where('grant_ref', $grantRef)->limit(1)->get()->getRowArray();
        self::assertSame('redeemed', (string) $status['status']);

        try {
            $redeem->handle($actor, $grantRef);
            self::fail('A second redemption of the same grant must fail with the typed transition failure.');
        } catch (InvalidTransitionException) {
            // expected: redeemed -> redeemed is not a legal transition.
        }

        self::assertSame(
            1,
            db()->table('download_events')->where('result', 'redeemed')->countAllResults(),
            'Exactly ONE redemption event exists for the grant (DEL-001).',
        );

        $row = db()->table('download_grants')->select('status')->where('grant_ref', $grantRef)->limit(1)->get()->getRowArray();
        self::assertSame('redeemed', (string) $row['status'], 'The failed second attempt never rolled the row back.');
    }

    // ----------------------------------------------------------------
    // CF-09 — purge idempotency + the complete-vs-purge race (AST-DC-01)
    // ----------------------------------------------------------------

    public function testCf09PurgeIsIdempotentAndTheRaceResolvesInTheWhereClause(): void
    {
        $actor = $this->actorContext(self::CREATOR, ['creator'], ['assets.upload']);

        // An abandoned session in the mid-complete window: 'uploading' with
        // staged bytes, TTL long past (the exact population the sweep owns).
        $session = $this->initiateCommand(new FixedClock('2026-12-18 09:00:00'))->handle(
            $actor,
            'private-master',
            'font-file',
            'otf',
            sessionTtlSeconds: 60,
        );
        $this->storage->put((string) $this->sessionRow((int) $session->id)['staging_key'], self::SFNT_BYTES, 'application/octet-stream');
        db()->table('asset_upload_sessions')->where('id', (int) $session->id)->update(['status' => 'uploading']);

        $repo    = DatabaseProvider::assetUploadSessionRepository();
        $cutoff  = '2026-12-18 10:05:00';
        $expired = $repo->findExpiredPreCompletion($cutoff);
        self::assertCount(1, $expired, 'The abandoned session is a purge candidate.');

        // The complete-vs-purge race: a completion lands between the select
        // and the conditional delete — the WHERE clause must refuse.
        db()->table('asset_upload_sessions')->where('id', (int) $session->id)->update(['status' => 'uploaded']);

        self::assertFalse(
            $repo->deleteOneIfStillExpired((int) $session->id, $cutoff),
            'A session completed between select and delete is NOT deleted (AST-DC-01).',
        );
        self::assertNotNull($this->sessionRow((int) $session->id), 'The survivor row still exists.');

        // The sweep itself: the survivor is not purge material anymore.
        $audit = new SpyAuditWriter();
        $purge = new PurgeExpiredUploadSessions($repo, $this->storage, $audit, new FixedClock($cutoff));
        $result = $purge->purge();

        self::assertSame(0, $result['candidates'], 'The completed survivor is no longer a candidate.');
        self::assertSame(0, $result['purged']);
        self::assertNotContains('asset.upload_session_purged', $audit->actions(), 'Zero audit rows for the survivor.');

        // Idempotency on the real purge material: an expired 'uploading'
        // session with staged bytes is purged ONCE, never twice.
        $session2 = $this->initiateCommand(new FixedClock('2026-12-18 09:00:00'))->handle(
            $actor,
            'private-master',
            'font-file',
            'otf',
            sessionTtlSeconds: 60,
        );
        $stagingKey2 = (string) $this->sessionRow((int) $session2->id)['staging_key'];
        $this->storage->put($stagingKey2, self::SFNT_BYTES, 'application/octet-stream');
        db()->table('asset_upload_sessions')->where('id', (int) $session2->id)->update(['status' => 'uploading']);

        $first = $purge->purge();
        self::assertSame(1, $first['candidates']);
        self::assertSame(1, $first['purged']);
        self::assertSame(1, $first['objects_deleted'], 'The staged bytes are deleted with their only DB anchor.');
        self::assertFalse($this->storage->exists($stagingKey2));
        self::assertNull($this->sessionRow((int) $session2->id), 'The row is gone.');
        self::assertContains('asset.upload_session_purged', $audit->actions(), 'The purge is audited.');

        $second = $purge->purge();
        self::assertSame(0, $second['candidates'], 'The second sweep is a no-op (idempotent).');
        self::assertSame(0, $second['purged']);
        self::assertSame(
            1,
            count(array_filter($audit->records, static fn (array $record): bool => $record['action'] === 'asset.upload_session_purged')),
            'No duplicate audit rows for the same purge.',
        );

        // The survivor from the race is still intact after both sweeps.
        self::assertNotNull($this->sessionRow((int) $session->id));
    }

    // ----------------------------------------------------------------
    // CF-10 — visibility roots (STR-001/STR-002)
    // ----------------------------------------------------------------

    public function testCf10VisibilityRootsAndTheQuarantineClassIsNeverCreatorSupplied(): void
    {
        self::assertSame('private-master', ObjectKey::forFinal(AssetVisibility::PRIVATE_MASTER, OpaqueId::generate(), 'otf')->root());
        self::assertSame('public', ObjectKey::forFinal(AssetVisibility::PUBLIC, OpaqueId::generate(), 'png')->root());
        self::assertSame('derived', ObjectKey::forFinal(AssetVisibility::DERIVED, OpaqueId::generate(), 'woff2')->root());
        self::assertSame('quarantine-staging', ObjectKey::forStaging(OpaqueId::generate(), 'otf')->root());

        try {
            ObjectKey::forFinal(AssetVisibility::QUARANTINE_STAGING, OpaqueId::generate(), 'otf');
            self::fail('A final key cannot use the quarantine root.');
        } catch (\InvalidArgumentException) {
            // expected: the value object refuses it.
        }

        // The command layer refuses the creator-supplied quarantine class too.
        $actor = $this->actorContext(self::CREATOR, ['creator'], ['assets.upload']);

        try {
            $this->initiateCommand()->handle($actor, 'quarantine-staging', 'font-file', 'otf');
            self::fail('InitiateUploadSession must refuse the quarantine-staging class.');
        } catch (\InvalidArgumentException) {
            // expected: system-internal class.
        }

        self::assertSame(0, db()->table('asset_upload_sessions')->countAllResults(), 'The refusal leaves no session row behind.');
    }

    // ----------------------------------------------------------------
    // GUARD-A — presignUpload() appears ONLY in its adapter definitions
    //           + the one sanctioned wiring command (S3-M02)
    // ----------------------------------------------------------------

    public function testGuardAPresignUploadRemainsUnwiredInProductionCode(): void
    {
        // S3-M02 wires presignUpload() into the upload-intent flow through
        // EXACTLY ONE sanctioned application command — the capability
        // issuer. Every other production site stays a definition.
        $sanctioned = [
            'modules/Asset/Infrastructure/Adapters/Storage/S3PresignedAdapterInterface.php',
            'modules/Asset/Infrastructure/Adapters/Storage/S3SigV4Adapter.php',
            'modules/Asset/Infrastructure/Adapters/Storage/S3SigV4UnavailableAdapter.php',
            'modules/Asset/Application/Commands/IssueUploadCapability.php',
        ];

        $violations = [];

        foreach ($this->productionPhpFiles() as $file) {
            if (in_array($file, $sanctioned, true)) {
                continue; // the seam's own definitions + the one sanctioned wiring
            }

            if (str_contains((string) file_get_contents($file), 'presignUpload(')) {
                $violations[] = $file;
            }
        }

        self::assertSame(
            [],
            $violations,
            "presignUpload() may appear ONLY in its adapter definitions and the ONE sanctioned wiring command (IssueUploadCapability, S3-M02):\n"
            . implode("\n", $violations),
        );
    }

    // ----------------------------------------------------------------
    // GUARD-B — the ASSET-S3 audit books stay consistent
    // ----------------------------------------------------------------

    public function testGuardBTheAssetS3AuditBooksStayConsistent(): void
    {
        $workOrder = ROOTPATH . 'docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md';
        $audit     = ROOTPATH . 'docs/audit/ASSET-S3/ASSET-S3-AUDIT.md';
        $reaMap    = ROOTPATH . 'docs/audit/ASSET-S3/REA-MAP.md';

        self::assertFileExists($workOrder, 'The owner work order is filed verbatim in the repo.');
        self::assertFileExists($audit);
        self::assertFileExists($reaMap);

        $auditText = (string) file_get_contents($audit);

        // The report's §2 documents findings 05/06 under ONE combined
        // heading ("AST-S3-05/06 — memory-heavy...") — the pair's documented
        // form. Every finding stays covered: 01..04 individually, the pair,
        // 07..09 individually.
        foreach (['AST-S3-01', 'AST-S3-02', 'AST-S3-03', 'AST-S3-04', 'AST-S3-05/06', 'AST-S3-07', 'AST-S3-08', 'AST-S3-09'] as $finding) {
            self::assertStringContainsString($finding, $auditText, sprintf('Finding %s stays documented in the audit report.', $finding));
        }

        self::assertStringContainsString('zero drift', $auditText, 'The zero-drift disposition stays recorded.');
        self::assertStringContainsString('VERIFIED', $auditText, 'The verified disposition stays recorded.');
    }

    // ----------------------------------------------------------------
    // Command builders (REAL repositories over the staged SQLite schema)
    // ----------------------------------------------------------------

    private function initiateCommand(?FixedClock $clock = null): InitiateUploadSession
    {
        return new InitiateUploadSession(
            DatabaseProvider::assetUploadSessionRepository(),
            $clock ?? new FixedClock(),
        );
    }

    private function completeCommand(?FixedClock $clock = null): CompleteUploadSession
    {
        return new CompleteUploadSession(
            DatabaseProvider::assetUploadSessionRepository(),
            DatabaseProvider::assetRepository(),
            DatabaseProvider::assetVersionRepository(),
            $this->storage,
            new BasicAssetValidator(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            $clock ?? new FixedClock(),
        );
    }

    private function processCommand(?AssetScannerInterface $scanner = null): ProcessUploadSession
    {
        return new ProcessUploadSession(
            DatabaseProvider::assetUploadSessionRepository(),
            DatabaseProvider::assetVersionRepository(),
            DatabaseProvider::assetRepository(),
            DatabaseProvider::assetScanResultRepository(),
            $scanner ?? new NoopAssetScanner(),
            new BasicAssetValidator(),
            $this->storage,
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );
    }

    private function requestDownload(FakeLicenseEntitlementQuery $entitlements): RequestDownload
    {
        $clock  = new FixedClock();
        $policy = new FixedDeliveryPolicy(0, 300);

        return new RequestDownload(
            new DatabaseDownloadGrantRepository(new DownloadGrantModel(), $clock),
            new DatabaseDownloadEventRepository(new DownloadEventModel(), $clock),
            new EntitlementAuthorizationQuery(
                $entitlements,
                new DatabaseDownloadGrantRepository(new DownloadGrantModel(), $clock),
                $clock,
                $policy,
            ),
            $entitlements,
            DatabaseProvider::assetVersionRepository(),
            new FakeStorageAdapter(false),
            new SpyOutbox(),
            new SpyAuditWriter(),
            $clock,
            $policy,
        );
    }

    private function redeemGrant(): RedeemGrant
    {
        $clock = new FixedClock();

        return new RedeemGrant(
            new DatabaseDownloadGrantRepository(new DownloadGrantModel(), $clock),
            new DatabaseDownloadEventRepository(new DownloadEventModel(), $clock),
            DatabaseProvider::assetVersionRepository(),
            new SpyAuditWriter(),
            $clock,
        );
    }

    // ----------------------------------------------------------------
    // Fixture helpers
    // ----------------------------------------------------------------

    private function completeAndProcess(\Common\Authorization\ActorContext $actor, string $bytes): int
    {
        $session = $this->initiateCommand()->handle($actor, 'private-master', 'font-file', 'otf');
        $this->writeTempFile($bytes, $tempPath);
        $this->completeCommand()->handle($actor, (int) $session->id, $tempPath);
        $this->processCommand()->handle($actor, (int) $session->id);

        return (int) $session->id;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sessionRow(int $id): ?array
    {
        return db()->table('asset_upload_sessions')->where('id', $id)->limit(1)->get()->getRowArray();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function versionRow(int $id): ?array
    {
        return db()->table('asset_versions')->where('id', $id)->limit(1)->get()->getRowArray();
    }

    private function writeTempFile(string $bytes, ?string &$path): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fm-s3m01-');
        file_put_contents($path, $bytes);
    }

    /**
     * Every production PHP file under modules/ and app/ (recursive).
     *
     * @return list<string>
     */
    private function productionPhpFiles(): array
    {
        $files = [];

        foreach (['modules', 'app'] as $root) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(ROOTPATH . $root, \FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    // ROOTPATH-relative, forward-slash normalized: the
                    // guard's allowlist compares repo-relative paths.
                    $files[] = ltrim(str_replace('\\', '/', str_replace(ROOTPATH, '', $file->getPathname())), '/');
                }
            }
        }

        sort($files);

        return $files;
    }

    private function removeDir(string $dir): void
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
