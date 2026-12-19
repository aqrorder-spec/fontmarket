<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Delivery;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Delivery\Domain\Entities\DownloadEvent;
use Modules\Delivery\Domain\Entities\DownloadGrant;
use Modules\Delivery\Infrastructure\Models\DownloadEventModel;
use Modules\Delivery\Infrastructure\Models\DownloadGrantModel;
use Modules\Delivery\Infrastructure\Repositories\DatabaseDownloadEventRepository;
use Modules\Delivery\Infrastructure\Repositories\DatabaseDownloadGrantRepository;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\Delivery\FixedClock;
use Tests\Support\TestCase;

/**
 * Delivery persistence over the SQLite tests lane (STR-008/STR-009): the
 * 2026-12-18-1000 migration staged with its parent FK tables (Delivery
 * staging mirrors the production migration order — see
 * DeliveryTestDatabase); grants insert with clock-stamped timestamps;
 * markRedeemed/markExpired touch only status + updated_at; the 24h
 * attempt window count skips revoked rows; the expiry sweep selects only
 * issued rows past TTL; buyer-scoped reads are newest-first and scoped.
 *
 * @covers STR-008 STR-009
 */
final class DatabaseDeliveryRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * Staging is explicit (DeliveryTestDatabase mirrors the production
     * migration order), so the trait's own migration runner stays off.
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER_A = 7;
    private const BUYER_B = 9;
    private const ENTITLEMENT = 4242;

    private DatabaseDownloadGrantRepository $grants;

    private DatabaseDownloadEventRepository $events;

    private int $assetVersionId;

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryTestDatabase::stageAll([self::BUYER_A, self::BUYER_B]);
        $this->assetVersionId = DeliveryTestDatabase::assetVersion(self::BUYER_B);

        // The lane enforces FKs: grants insert through the REPOSITORY (not
        // the grant() fixture), so the entitlement parent chain must be
        // staged here too.
        DeliveryTestDatabase::ensureEntitlement(self::ENTITLEMENT, self::BUYER_A, $this->assetVersionId);

        $this->grants = new DatabaseDownloadGrantRepository(
            new DownloadGrantModel(),
            new FixedClock(),
        );

        $this->events = new DatabaseDownloadEventRepository(
            new DownloadEventModel(),
            new FixedClock(),
        );
    }

    protected function tearDown(): void
    {
        DeliveryTestDatabase::regressAll();

        parent::tearDown();
    }

    public function testInsertPersistsGrantRowWithClockTimestamps(): void
    {
        $stored = $this->grants->insert($this->grantFixture('DG-integration-one'));

        self::assertGreaterThan(0, (int) $stored->id);
        self::assertSame('2026-12-18 10:00:00', $stored->createdAt, 'Clock-stamped, not wall-clock.');

        $row = $this->grantRow((int) $stored->id);

        self::assertSame('DG-integration-one', $row['grant_ref']);
        self::assertSame(self::ENTITLEMENT, (int) $row['entitlement_id']);
        self::assertSame(self::BUYER_A, (int) $row['buyer_id']);
        self::assertSame($this->assetVersionId, (int) $row['asset_version_id']);
        self::assertSame('private/m/delivery-integration.otf', $row['object_key']);
        self::assertSame('proxied', $row['delivery_mode']);
        self::assertNull($row['url']);
        self::assertSame('issued', $row['status']);
        self::assertSame(0, (int) $row['attempts']);
        self::assertSame('2026-12-18 10:05:00', $row['expires_at']);
        self::assertSame('2026-12-18 10:00:00', $row['created_at']);
    }

    public function testFindByRefResolvesStoredGrantAndMissesUnknownRefs(): void
    {
        $stored = $this->grants->insert($this->grantFixture('DG-byref'));

        $found  = $this->grants->findByRef('DG-byref');
        $missed = $this->grants->findByRef('DG-unknown');

        self::assertNotNull($found);
        self::assertSame((int) $stored->id, (int) $found->id);
        self::assertNull($missed);
    }

    public function testMarkRedeemedTouchesOnlyStatusAndTimestamp(): void
    {
        $stored = $this->grants->insert($this->grantFixture('DG-redeem'));

        $this->grants->markRedeemed((int) $stored->id, new \DateTimeImmutable('2026-12-18 10:01:00'));

        $row = $this->grantRow((int) $stored->id);

        self::assertSame('redeemed', $row['status']);
        self::assertSame('2026-12-18 10:01:00', $row['updated_at']);
        self::assertSame('DG-redeem', $row['grant_ref'], 'Identity columns are frozen.');
        self::assertSame('private/m/delivery-integration.otf', $row['object_key']);
        self::assertSame('2026-12-18 10:05:00', $row['expires_at']);
    }

    public function testCountIssuedSinceSelectsTheWindowAndSkipsRevoked(): void
    {
        $one = $this->grants->insert($this->grantFixture('DG-count-one'));
        $this->grants->insert($this->grantFixture('DG-count-two'));
        $third = $this->grants->insert($this->grantFixture('DG-count-revoked'));

        db()->table('download_grants')->where('id', (int) $third->id)->update(['status' => 'revoked']);

        // FixedClock stamps every fixture at 2026-12-18 10:00:00.
        self::assertSame(2, $this->grants->countIssuedSince(self::ENTITLEMENT, new \DateTimeImmutable('2026-12-18 09:00:00')), 'Two live issuances inside the window.');
        self::assertSame(2, $this->grants->countIssuedSince(self::ENTITLEMENT, new \DateTimeImmutable('2026-12-18 10:00:00')), 'Inclusive lower bound.');
        self::assertSame(0, $this->grants->countIssuedSince(self::ENTITLEMENT, new \DateTimeImmutable('2026-12-18 11:00:00')), 'Everything outside the window.');
        self::assertSame(0, $this->grants->countIssuedSince(999, new \DateTimeImmutable('2026-12-18 09:00:00')), 'Entitlement scope is exact.');
        self::assertNotSame(0, (int) $one->id);
    }

    public function testListExpiredSelectsIssuedPastTtlOnly(): void
    {
        $past = $this->grants->insert($this->grantFixture('DG-expired-past', expiresAt: '2026-12-18 09:00:00'));
        $this->grants->insert($this->grantFixture('DG-expired-future', expiresAt: '2026-12-18 10:05:00'));

        $redeemed = $this->grants->insert($this->grantFixture('DG-expired-redeemed', expiresAt: '2026-12-18 09:00:00'));
        $this->grants->markRedeemed((int) $redeemed->id, new \DateTimeImmutable('2026-12-18 10:00:00'));

        $selected = $this->grants->listExpired(new \DateTimeImmutable('2026-12-18 10:00:00'), 10);

        self::assertCount(1, $selected, 'Only issued grants past TTL are swept.');
        self::assertSame('DG-expired-past', $selected[0]->grantRef);
    }

    public function testLatestActiveForBuyerPicksNewestIssuedGrant(): void
    {
        $this->grants->insert($this->grantFixture('DG-active-first'));
        $this->grants->insert($this->grantFixture('DG-active-second'));

        $latestForA = $this->grants->latestActiveForBuyer(self::ENTITLEMENT, self::BUYER_A);
        $noneForB  = $this->grants->latestActiveForBuyer(self::ENTITLEMENT, self::BUYER_B);

        self::assertNotNull($latestForA);
        self::assertSame('DG-active-second', $latestForA->grantRef, 'Newest still-issued grant wins.');
        self::assertNull($noneForB, 'A foreign buyer resolves nothing (IDOR anchor).');
    }

    public function testListForBuyerEntitlementIsNewestFirstAndBuyerScoped(): void
    {
        $this->grants->insert($this->grantFixture('DG-list-one'));
        $this->grants->insert($this->grantFixture('DG-list-two'));
        $this->grants->insert($this->grantFixture('DG-list-foreign', self::BUYER_B));

        $rows = $this->grants->listForBuyerEntitlement(self::BUYER_A, self::ENTITLEMENT);

        self::assertCount(2, $rows);
        self::assertSame(['DG-list-two', 'DG-list-one'], array_map(
            static fn (DownloadGrant $grant): string => $grant->grantRef,
            $rows,
        ), 'Newest first, buyer scoped.');
    }

    public function testEventAppendAndBoundedReads(): void
    {
        $grant = $this->grants->insert($this->grantFixture('DG-events'));

        $this->events->append(DownloadEvent::record($grant->id, self::ENTITLEMENT, self::BUYER_A, $this->assetVersionId, 'granted', null, 'req_a'));
        $this->events->append(DownloadEvent::record(null, null, self::BUYER_B, null, 'denied', 'no_entitlement', 'req_b'));
        $this->events->append(DownloadEvent::record($grant->id, self::ENTITLEMENT, self::BUYER_A, $this->assetVersionId, 'redeemed', null, 'req_a'));

        $forEntitlement = $this->events->listForEntitlement(self::ENTITLEMENT, 50);

        self::assertCount(2, $forEntitlement, 'Entitlement-scoped read skips the denial.');
        self::assertSame('redeemed', $forEntitlement[0]->result, 'Newest first.');
        self::assertSame('granted', $forEntitlement[1]->result);

        $recent = $this->events->recent(2);

        self::assertCount(2, $recent, 'The recent read is bounded.');
        self::assertSame(['redeemed', 'denied'], array_map(
            static fn (DownloadEvent $event): string => $event->result,
            $recent,
        ), 'Any-scope recent read, newest first.');
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function grantFixture(string $grantRef, int $buyerId = self::BUYER_A, string $expiresAt = '2026-12-18 10:05:00'): DownloadGrant
    {
        return DownloadGrant::issue(
            $grantRef,
            self::ENTITLEMENT,
            $buyerId,
            $this->assetVersionId,
            'private/m/delivery-integration.otf',
            'proxied',
            null,
            $expiresAt,
        );
    }

    /**
     * @return array<string, string|null>
     */
    private function grantRow(int $id): array
    {
        $row = db()->table('download_grants')
            ->select('grant_ref, entitlement_id, buyer_id, asset_version_id, object_key, delivery_mode, url, status, attempts, expires_at, created_at, updated_at')
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row ?? [];
    }
}
