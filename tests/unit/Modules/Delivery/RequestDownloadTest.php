<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Delivery;

use Common\Authorization\Permissions;
use Modules\Asset\Application\DTO\TemporaryAccess;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Delivery\Application\Commands\RequestDownload;
use Modules\Delivery\Application\Queries\EntitlementAuthorizationQuery;
use Modules\Delivery\Domain\Exceptions\DownloadNotAuthorized;
use Modules\Delivery\Application\Contracts\DeliveryPolicyInterface;
use Tests\Support\Delivery\FakeAssetVersionRepository;
use Tests\Support\Delivery\FakeLicenseEntitlementQuery;
use Tests\Support\Delivery\FakeStorageAdapter;
use Tests\Support\Delivery\FixedClock;
use Tests\Support\Delivery\InMemoryDownloadEventRepository;
use Tests\Support\Delivery\InMemoryDownloadGrantRepository;
use Tests\Support\Delivery\SpyAuditWriter;
use Tests\Support\Delivery\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Download request pipeline (STR-008/STR-009; PRD §6.8 lifecycle):
 * denials are recorded BEFORE the throw; the granted path writes exactly
 * one grant row + one granted event (one db transaction at the command
 * level over the in-memory fakes), emits both outbox events, audits
 * WITHOUT the presigned URL, and issues presigned vs proxied temporary
 * access per the storage adapter's capability.
 *
 * @covers STR-008 STR-009
 */
final class RequestDownloadTest extends TestCase
{
    private const BUYER = 7;
    private const ENTITLEMENT = 5;
    private const ASSET_VERSION = 55;

    private InMemoryDownloadGrantRepository $grants;

    private InMemoryDownloadEventRepository $events;

    private FakeLicenseEntitlementQuery $entitlements;

    private FakeAssetVersionRepository $versions;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->grants       = new InMemoryDownloadGrantRepository();
        $this->events       = new InMemoryDownloadEventRepository();
        $this->entitlements = new FakeLicenseEntitlementQuery();
        $this->versions     = new FakeAssetVersionRepository();
        $this->outbox       = new SpyOutbox();
        $this->audit        = new SpyAuditWriter();
    }

    // ----------------------------------------------------------------
    // STR-008: denials are denied AND recorded (before the throw)
    // ----------------------------------------------------------------

    public function testDeniedWithoutEntitlementIsRecordedBeforeTheThrow(): void
    {
        try {
            $this->command(new FakeStorageAdapter(false))->handle($this->actor(), self::ENTITLEMENT);
            $this->fail('A request without entitlement must throw DownloadNotAuthorized.');
        } catch (DownloadNotAuthorized) {
            // expected — but the event row must already exist (STR-008).
        }

        self::assertCount(1, $this->events->rows());

        $recorded = $this->events->rows()[0];

        self::assertSame('denied', $recorded['result']);
        self::assertSame('no_entitlement', $recorded['reason']);
        self::assertSame(self::BUYER, (int) $recorded['buyer_id']);
        self::assertSame('req_test', (string) $recorded['correlation_id']);
        self::assertNull($recorded['entitlement_id']);

        self::assertSame([], $this->grants->rows(), 'No grant is issued for a denied request.');
        self::assertSame([], $this->outbox->events);
        self::assertSame([], $this->audit->entries);
    }

    public function testRevokedEntitlementIsDeniedAndRecorded(): void
    {
        $this->entitlements->addRow([
            'id'               => self::ENTITLEMENT,
            'buyer_id'         => self::BUYER,
            'status'           => 'revoked',
            'asset_version_id' => self::ASSET_VERSION,
            'order_number'     => 'FM-DeliveryUnit000000002',
            'price_minor'      => 1000,
        ]);

        try {
            $this->command(new FakeStorageAdapter(false))->handle($this->actor(), self::ENTITLEMENT);
            $this->fail('A revoked entitlement must throw DownloadNotAuthorized.');
        } catch (DownloadNotAuthorized $failure) {
            self::assertStringContainsString('revoked', $failure->getMessage());
        }

        $recorded = $this->events->rows()[0];

        self::assertSame('denied', $recorded['result']);
        self::assertSame('revoked', $recorded['reason']);
        self::assertSame(self::ENTITLEMENT, (int) $recorded['entitlement_id']);
    }

    public function testNotReadyVersionIsDeniedAndRecorded(): void
    {
        $this->stageActiveEntitlement();

        try {
            $this->command(new FakeStorageAdapter(false))->handle($this->actor(), self::ENTITLEMENT);
            $this->fail('A missing asset version must throw DownloadNotAuthorized.');
        } catch (DownloadNotAuthorized) {
            // expected.
        }

        $recorded = $this->events->rows()[0];

        self::assertSame('denied', $recorded['result']);
        self::assertSame('not_ready', $recorded['reason']);
        self::assertSame(self::ASSET_VERSION, (int) $recorded['asset_version_id']);
    }

    // ----------------------------------------------------------------
    // Granted path: exactly one grant + one granted event, both postures
    // ----------------------------------------------------------------

    public function testGrantedPresignedPathIssuesGrantAndEventExactlyOnce(): void
    {
        $this->stageActiveEntitlement();
        $this->stageReadyVersion();

        $access = $this->command(new FakeStorageAdapter(true))->handle($this->actor(), self::ENTITLEMENT);

        self::assertInstanceOf(TemporaryAccess::class, $access);
        self::assertFalse($access->isProxied());
        self::assertStringContainsString('storage.example.test', (string) $access->url);
        self::assertSame(self::ASSET_VERSION, $access->assetVersionId);
        self::assertSame(self::ENTITLEMENT, $access->entitlementId);
        self::assertSame('2026-12-18 10:05:00', $access->expiresAt, 'Short TTL (300s) from the fixed clock.');

        self::assertCount(1, $this->grants->rows(), 'Exactly one grant row per issuance (STR-008).');

        $grantRow = array_values($this->grants->rows())[0];

        self::assertStringStartsWith('DG-', (string) $grantRow['grant_ref']);
        self::assertSame('presigned', $grantRow['delivery_mode']);
        // AST-DC-07 (batch C): the presigned URL returns to the buyer in
        // TemporaryAccess (the redirect target) and is NEVER persisted —
        // the grant row carries mode + expiry only.
        self::assertNull($grantRow['url'], 'The bearer credential never lands at rest (DEL-002).');
        self::assertSame('issued', $grantRow['status']);
        self::assertSame(self::ENTITLEMENT, (int) $grantRow['entitlement_id']);
        self::assertSame(self::BUYER, (int) $grantRow['buyer_id']);
        self::assertSame(self::ASSET_VERSION, (int) $grantRow['asset_version_id']);
        self::assertSame('private/2fJ7xKq9vBq2T3wR1mN5aB.otf', $grantRow['object_key'], 'Object key resolved server-side.');
        self::assertSame('2026-12-18 10:05:00', $grantRow['expires_at']);

        self::assertCount(1, $this->events->rows());

        $grantedEvent = $this->events->rows()[0];

        self::assertSame('granted', $grantedEvent['result']);
        self::assertNull($grantedEvent['reason']);
        self::assertSame(self::BUYER, (int) $grantedEvent['buyer_id']);
        self::assertSame(1, (int) $grantedEvent['grant_id']);

        self::assertSame(
            ['delivery.download_requested', 'delivery.download_completed'],
            $this->outbox->names(),
            'Both lifecycle events ride the outbox on the granted path.',
        );

        self::assertCount(1, $this->audit->entries);
        self::assertSame('delivery.download_granted', $this->audit->entries[0]['action']);

        // STR-008 presigned-URL cautions: the bearer credential never
        // reaches the audit context.
        self::assertArrayNotHasKey('url', $this->audit->entries[0]['context']);
        self::assertStringNotContainsString('storage.example.test', $this->audit->serializedContext());
    }

    public function testTheGrantTtlFollowsTheLivePolicySetting(): void
    {
        $this->stageActiveEntitlement();
        $this->stageReadyVersion();

        // SET-001 (wave 4): Marketplace.downloadUrlTtlSeconds = 90 drives
        // BOTH the grant window and the presigned-URL TTL (the pre-wave-4
        // posture was the frozen 300s constant).
        $access = $this->commandWithPolicy(new FakeStorageAdapter(true), new \Tests\Support\Delivery\FixedDeliveryPolicy(0, 90))
            ->handle($this->actor(), self::ENTITLEMENT);

        self::assertSame('2026-12-18 10:01:30', $access->expiresAt, 'The grant window is policy-driven (90s).');
        self::assertStringContainsString('ttl=90', (string) $access->url, 'The presigned URL window is policy-driven (90s).');

        $grantRow = array_values($this->grants->rows())[0];

        self::assertSame('2026-12-18 10:01:30', $grantRow['expires_at']);
    }

    public function testGrantedProxiedPathWhenTheAdapterCannotPresign(): void
    {
        $this->stageActiveEntitlement();
        $this->stageReadyVersion();

        $access = $this->command(new FakeStorageAdapter(false))->handle($this->actor(), self::ENTITLEMENT);

        self::assertTrue($access->isProxied());
        self::assertNull($access->url);

        $grantRow = array_values($this->grants->rows())[0];

        self::assertSame('proxied', $grantRow['delivery_mode']);
        self::assertNull($grantRow['url']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function command(FakeStorageAdapter $storage): RequestDownload
    {
        return $this->commandWithPolicy($storage, new \Tests\Support\Delivery\FixedDeliveryPolicy(0, 300));
    }

    /**
     * SET-001 (wave 4): the policy-parameterized construction — the live
     * settings-backed policy drives the TTL/limit; fixed doubles pin
     * values for the lanes.
     */
    private function commandWithPolicy(FakeStorageAdapter $storage, DeliveryPolicyInterface $policy): RequestDownload
    {
        $clock = new FixedClock();

        $authorization = new EntitlementAuthorizationQuery(
            $this->entitlements,
            $this->grants,
            $clock,
            $policy,
        );

        return new RequestDownload(
            $this->grants,
            $this->events,
            $authorization,
            $this->entitlements,
            $this->versions,
            $storage,
            $this->outbox,
            $this->audit,
            $clock,
            $policy,
        );
    }

    private function stageActiveEntitlement(): void
    {
        $this->entitlements->addRow([
            'id'               => self::ENTITLEMENT,
            'buyer_id'         => self::BUYER,
            'status'           => 'active',
            'asset_version_id' => self::ASSET_VERSION,
            'order_number'     => 'FM-DeliveryUnit000000001',
            'price_minor'      => 1000,
        ]);
    }

    private function stageReadyVersion(): void
    {
        $this->versions->add(new AssetVersion(
            id: self::ASSET_VERSION,
            assetId: 1,
            versionNo: 1,
            objectKey: ObjectKey::fromString('private/2fJ7xKq9vBq2T3wR1mN5aB.otf'),
            status: UploadStatus::READY,
            checksumSha256: null,
            sizeBytes: null,
            contentType: 'font/otf',
            storageBucket: 'local',
            encryption: null,
            uploadedBy: 2,
            createdAt: '2026-12-18 09:00:00',
            updatedAt: '2026-12-18 09:00:00',
        ));
    }

    private function actor(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(self::BUYER, ['buyer'], [Permissions::DOWNLOADS_REQUEST]);
    }
}
