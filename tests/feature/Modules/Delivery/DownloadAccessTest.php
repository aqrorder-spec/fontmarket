<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Delivery;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Common\Authorization\Permissions;
use Modules\Delivery\Application\Commands\RedeemGrant;
use Modules\Delivery\Application\Commands\RequestDownload;
use Modules\Delivery\Application\Queries\EntitlementAuthorizationQuery;
use Modules\Delivery\Domain\Exceptions\DownloadNotAuthorized;
use Modules\Delivery\Domain\Exceptions\GrantNotFound;
use Modules\Delivery\Infrastructure\Models\DownloadEventModel;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Modules\Delivery\Infrastructure\Models\DownloadGrantModel;
use Modules\Delivery\Infrastructure\Repositories\DatabaseDownloadEventRepository;
use Modules\Delivery\Infrastructure\Repositories\DatabaseDownloadGrantRepository;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\Delivery\FakeAssetVersionRepository;
use Tests\Support\Delivery\FakeLicenseEntitlementQuery;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Tests\Support\Delivery\FakeStorageAdapter;
use Tests\Support\Delivery\FixedClock;
use Tests\Support\Delivery\SpyAuditWriter;
use Tests\Support\Delivery\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Account downloads access control (STR-008/STR-009; CHK-003 posture):
 * the /account/downloads surface requires a session; a request without
 * entitlement is denied AND recorded (download_events row); another
 * buyer's grant ref is GrantNotFound without existence reveal; the owner
 * redeems their own grant through the real database repositories.
 *
 * @covers STR-008 STR-009
 */
final class DownloadAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Tables are staged explicitly (DeliveryTestDatabase mirrors the
     * production migration order incl. the FK parents).
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER_A = 7;
    private const BUYER_B = 9;
    private const ENTITLEMENT = 4242;

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryTestDatabase::stageAll([self::BUYER_A, self::BUYER_B]);

        $this->assetVersionId = DeliveryTestDatabase::assetVersion(self::BUYER_B);
        $this->grantRef       = DeliveryTestDatabase::grant(self::ENTITLEMENT, self::BUYER_A, $this->assetVersionId);

        // §6.12 analytics lane: the denial arms record delivery.download_failed
        // through the real cross-module recorder — the analytics table must
        // exist in this lane for the row assertions (guarded once-create).
        if (! \Tests\Support\Table::exists('analytics_events')) {
            (new CreateAnalyticsTables())->up();
        }
    }

    protected function tearDown(): void
    {
        DeliveryTestDatabase::regressAll();
        \Tests\Support\Table::clear('analytics_events');

        parent::tearDown();
    }

    private int $assetVersionId;

    private string $grantRef;

    // ----------------------------------------------------------------
    // Session gate (AUTH-004 posture: /account/downloads behind the
    // session filter)
    // ----------------------------------------------------------------

    public function testGuestIsRedirectedToLoginOnPost(): void
    {
        $result = $this->post('account/downloads/5', [csrf_token() => csrf_hash()]);

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString(
            'login',
            (string) $result->getRedirectUrl(),
            'The session filter pushes unauthenticated visitors to the login entry.',
        );
    }

    public function testGuestIsRedirectedToLoginOnStream(): void
    {
        $result = $this->get('account/downloads/5/latest');

        $result->assertStatus(302);
        $result->assertRedirect();
    }

    // ----------------------------------------------------------------
    // STR-008: request without entitlement is denied AND recorded
    // ----------------------------------------------------------------

    public function testPostWithoutEntitlementIsDeniedAndRecorded(): void
    {
        $command = $this->requestDownload(new FakeLicenseEntitlementQuery());

        try {
            $command->handle(
                $this->actorContext(self::BUYER_A, ['buyer'], [Permissions::DOWNLOADS_REQUEST]),
                self::ENTITLEMENT,
            );
            $this->fail('A request without entitlement must throw DownloadNotAuthorized.');
        } catch (DownloadNotAuthorized) {
            // expected — recorded first (STR-008).
        }

        $row = db()->table('download_events')
            ->select('result, reason, buyer_id, correlation_id, grant_id, entitlement_id')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertNotNull($row, 'The denial is recorded in download_events.');
        self::assertSame('denied', $row['result']);
        self::assertSame('no_entitlement', $row['reason']);
        self::assertSame(self::BUYER_A, (int) $row['buyer_id']);
        self::assertSame('req_test', $row['correlation_id']);
        self::assertNull($row['grant_id']);

        $grantCount = db()->table('download_grants')->countAllResults();

        self::assertSame(1, $grantCount, 'Only the staged fixture grant exists — no issuance for a denied request.');

        // §6.12 minimum name delivery.download_failed (session-8 wiring):
        // the denial arm ALSO records an analytics row before the throw.
        $analyticsRow = db()->table('analytics_events')
            ->where('event_name', 'delivery.download_failed')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertNotNull($analyticsRow, 'The denial also records delivery.download_failed.');
        self::assertSame(self::BUYER_A, (int) $analyticsRow['actor_id']);

        $payload = json_decode((string) $analyticsRow['payload'], true);

        self::assertSame('no_entitlement', $payload['reason']);
    }

    // ----------------------------------------------------------------
    // Invariant 8: another buyer's grant ref is denied
    // ----------------------------------------------------------------

    public function testAnotherBuyersGrantRefIsDeniedForRedemption(): void
    {
        $redeem = $this->redeemGrant();

        try {
            $redeem->handle(
                $this->actorContext(self::BUYER_B, ['buyer'], [Permissions::DOWNLOADS_REQUEST]),
                $this->grantRef,
            );
            $this->fail('Another buyer\'s grant ref must throw GrantNotFound (invariant 8).');
        } catch (GrantNotFound) {
            // expected — indistinguishable from an unknown ref.
        }

        $row = db()->table('download_grants')
            ->select('status')
            ->where('grant_ref', $this->grantRef)
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertSame('issued', $row['status'], 'No state change for a foreign ref probe.');

        $eventCount = db()->table('download_events')->countAllResults();

        self::assertSame(0, $eventCount, 'Nothing recorded for a foreign ref probe.');
    }

    public function testOwnerRedeemsTheirOwnGrant(): void
    {
        $redeem = $this->redeemGrant();

        $redeemed = $redeem->handle(
            $this->actorContext(self::BUYER_A, ['buyer'], [Permissions::DOWNLOADS_REQUEST]),
            $this->grantRef,
        );

        // The grant row carries the SERVER-HELD object key from the fixture
        // (DeliveryTestDatabase::grant default), not the version's key.
        self::assertSame('private/delivery-grant-00000001.otf', $redeemed->objectKey);

        $row = db()->table('download_grants')
            ->select('status')
            ->where('grant_ref', $this->grantRef)
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertSame('redeemed', $row['status']);

        $eventRow = db()->table('download_events')
            ->select('result, buyer_id, grant_id')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertSame('redeemed', $eventRow['result']);
        self::assertSame(self::BUYER_A, (int) $eventRow['buyer_id']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * RequestDownload over the REAL database repositories + canned
     * License/Asset/storage seams (STR-008 recording hits the staged DB).
     */
    private function requestDownload(FakeLicenseEntitlementQuery $entitlements): RequestDownload
    {
        $clock  = new FixedClock();
        $policy = new \Tests\Support\Delivery\FixedDeliveryPolicy(0, 300);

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
            $this->fakeVersions(),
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
            $this->fakeVersions(),
            new SpyAuditWriter(),
            $clock,
        );
    }

    private function fakeVersions(): FakeAssetVersionRepository
    {
        // Only the content-type fact is consumed by RedeemGrant; the object
        // key always comes from the grant row (server-held).
        return new FakeAssetVersionRepository([
            new AssetVersion(
                id: $this->assetVersionId,
                assetId: 1,
                versionNo: 1,
                objectKey: ObjectKey::fromString('private/mFeatureFake0000000000.otf'),
                status: UploadStatus::READY,
                checksumSha256: null,
                sizeBytes: null,
                contentType: 'font/otf',
                storageBucket: 'local',
                encryption: null,
                uploadedBy: self::BUYER_B,
                createdAt: '2026-12-18 09:00:00',
                updatedAt: '2026-12-18 09:00:00',
            ),
        ]);
    }
}
