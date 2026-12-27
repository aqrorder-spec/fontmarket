<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Delivery;

use Common\Authorization\Permissions;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Delivery\Application\Commands\RedeemGrant;
use Modules\Delivery\Application\DTO\RedeemedDownload;
use Modules\Delivery\Domain\Entities\DownloadGrant;
use Modules\Delivery\Domain\Exceptions\GrantExpired;
use Modules\Delivery\Domain\Exceptions\GrantNotFound;
use Tests\Support\Delivery\FakeAssetVersionRepository;
use Tests\Support\Delivery\FixedClock;
use Tests\Support\Delivery\InMemoryDownloadEventRepository;
use Tests\Support\Delivery\InMemoryDownloadGrantRepository;
use Tests\Support\Delivery\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * Proxied-delivery redemption (STR-008): lazy expiry (marked + recorded +
 * GrantExpired), invariant 8 (a foreign buyer's ref is
 * GrantNotFound-without-reveal), and the happy path (redeemed + event +
 * audit + presentation facts).
 *
 * @covers STR-008 STR-009
 */
final class RedeemGrantTest extends TestCase
{
    private const BUYER = 7;
    private const BUYER_B = 9;
    private const ENTITLEMENT = 5;
    private const ASSET_VERSION = 55;
    // ObjectKey pattern: prefix/ + exactly 22 base62 chars + .ext.
    private const OBJECT_KEY = 'private/mDeliveryUnit000000000.otf';

    private InMemoryDownloadGrantRepository $grants;

    private InMemoryDownloadEventRepository $events;

    private FakeAssetVersionRepository $versions;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->grants = new InMemoryDownloadGrantRepository();
        $this->events = new InMemoryDownloadEventRepository();
        $this->audit  = new SpyAuditWriter();

        $this->versions = new FakeAssetVersionRepository([
            new AssetVersion(
                id: self::ASSET_VERSION,
                assetId: 1,
                versionNo: 1,
                objectKey: ObjectKey::fromString(self::OBJECT_KEY),
                status: UploadStatus::READY,
                checksumSha256: null,
                sizeBytes: null,
                contentType: 'font/otf',
                storageBucket: 'local',
                encryption: null,
                uploadedBy: 2,
                createdAt: '2026-12-18 09:00:00',
                updatedAt: '2026-12-18 09:00:00',
            ),
        ]);
    }

    public function testExpiredGrantIsMarkedExpiredAndRecordedBeforeTheThrow(): void
    {
        // FixedClock now = 2026-12-18 10:00:00; the grant expired at 09:59:59.
        $this->seedGrant('DG-expired', self::BUYER, '2026-12-18 09:59:59');

        try {
            $this->command()->handle($this->actor(self::BUYER), 'DG-expired');
            $this->fail('An expired grant must throw GrantExpired.');
        } catch (GrantExpired) {
            // expected — after the mark + record.
        }

        self::assertSame('expired', $this->grants->rows()[1]['status'], 'issued -> expired persisted.');

        $recorded = $this->events->rows()[0];

        self::assertSame('expired', $recorded['result']);
        self::assertSame('ttl_elapsed', $recorded['reason']);
    }

    public function testForeignBuyersGrantRefIsDeniedWithoutExistenceReveal(): void
    {
        $this->seedGrant('DG-foreign', self::BUYER, '2026-12-18 10:05:00');

        try {
            $this->command()->handle($this->actor(self::BUYER_B), 'DG-foreign');
            $this->fail('Another buyer\'s grant ref must throw GrantNotFound (invariant 8).');
        } catch (GrantNotFound) {
            // expected — same outcome as an unknown ref.
        }

        self::assertSame('issued', $this->grants->rows()[1]['status'], 'No state change for a foreign ref.');
        self::assertSame([], $this->events->rows(), 'Nothing recorded for a foreign ref probe.');
    }

    public function testUnknownRefThrowsGrantNotFound(): void
    {
        try {
            $this->command()->handle($this->actor(self::BUYER), 'DG-does-not-exist');
            $this->fail('An unknown ref must throw GrantNotFound.');
        } catch (GrantNotFound) {
            // expected.
        }

        self::assertSame([], $this->events->rows());
    }

    public function testHappyPathRedeemsRecordsAndReturnsPresentationFacts(): void
    {
        $this->seedGrant('DG-happy', self::BUYER, '2026-12-18 10:05:00');

        $redeemed = $this->command()->handle($this->actor(self::BUYER), 'DG-happy');

        self::assertInstanceOf(RedeemedDownload::class, $redeemed);
        self::assertSame(self::OBJECT_KEY, $redeemed->objectKey);
        self::assertSame('font/otf', $redeemed->contentType);
        // S3-M08 (AST-S3-08): the filename contract changed — the policy
        // fallback (no title query wired here) is server-generated and
        // carries the version's own extension instead of the grant ref.
        self::assertSame('fontmarket-asset-55.otf', $redeemed->fileName);
        self::assertSame('proxied', $redeemed->deliveryMode);
        self::assertSame('DG-happy', $redeemed->grant['grant_ref']);

        self::assertSame('redeemed', $this->grants->rows()[1]['status'], 'issued -> redeemed persisted.');

        $recorded = $this->events->rows()[0];

        self::assertSame('redeemed', $recorded['result']);
        self::assertSame(self::BUYER, (int) $recorded['buyer_id']);
        self::assertSame(1, (int) $recorded['grant_id']);

        self::assertCount(1, $this->audit->entries);
        self::assertSame('delivery.download_redeemed', $this->audit->entries[0]['action']);
        self::assertStringNotContainsString(self::OBJECT_KEY, $this->audit->serializedContext(), 'Server-held object key stays out of the audit trail.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function command(): RedeemGrant
    {
        return new RedeemGrant(
            $this->grants,
            $this->events,
            $this->versions,
            $this->audit,
            new FixedClock(),
        );
    }

    private function seedGrant(string $grantRef, int $buyerId, string $expiresAt): void
    {
        $this->grants->insert(DownloadGrant::issue(
            $grantRef,
            self::ENTITLEMENT,
            $buyerId,
            self::ASSET_VERSION,
            self::OBJECT_KEY,
            'proxied',
            null,
            $expiresAt,
        ));
    }

    private function actor(int $buyerId): \Common\Authorization\ActorContext
    {
        return $this->actorContext($buyerId, ['buyer'], [Permissions::DOWNLOADS_REQUEST]);
    }
}
