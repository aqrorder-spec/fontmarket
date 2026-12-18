<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\License;

use Modules\License\Application\Commands\IssueEntitlementsForOrder;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Enums\EntitlementStatus;
use Tests\Support\License\FakeOrderSnapshotQuery;
use Tests\Support\License\FakeOrderStatusMutation;
use Tests\Support\License\FixedClock;
use Tests\Support\License\InMemoryEntitlementRepository;
use Tests\Support\License\InMemoryLicenseSnapshotRepository;
use Tests\Support\License\SpyAuditWriter;
use Tests\Support\License\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Entitlement issuance unit coverage (LIC-003; unit lane per
 * CONVENTIONS.md — frozen Order seam fakes, in-memory repositories).
 *
 * The command's transaction wrapper opens the shared SQLite tests
 * connection; no tables are required for these paths (the paired inserts
 * are captured by the in-memory repository fakes).
 *
 * @covers LIC-003
 */
final class IssueEntitlementsForOrderTest extends TestCase
{
    private InMemoryEntitlementRepository $entitlements;
    private InMemoryLicenseSnapshotRepository $snapshots;
    private FakeOrderSnapshotQuery $orders;
    private FakeOrderStatusMutation $orderStatus;
    private SpyOutbox $outbox;
    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entitlements = new InMemoryEntitlementRepository();
        $this->snapshots    = new InMemoryLicenseSnapshotRepository();
        $this->orders       = new FakeOrderSnapshotQuery(5, 'FM-TEST-0500', 'paid', 7, 'USD', [
            FakeOrderSnapshotQuery::item(101, 201, FakeOrderSnapshotQuery::licenseSnapshotPayload()),
            FakeOrderSnapshotQuery::item(102, 202, FakeOrderSnapshotQuery::licenseSnapshotPayload(1, 'v1')),
        ]);
        $this->orderStatus = new FakeOrderStatusMutation();
        $this->outbox      = new SpyOutbox();
        $this->audit       = new SpyAuditWriter();
    }

    private function command(): IssueEntitlementsForOrder
    {
        return new IssueEntitlementsForOrder(
            $this->orders,
            $this->orderStatus,
            $this->entitlements,
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    public function testPaidOrderWithTwoItemsGrantsTwoEntitlementsAndMarksFulfilledOnce(): void
    {
        $granted = $this->command()->issue(5);

        $this->assertSame(2, $granted);
        $this->assertCount(2, $this->entitlements->rows);
        $this->assertSame([5], $this->orderStatus->fulfilledOrderIds(), 'markFulfilled must be called exactly once for the order.');

        // Both grants share the issuance transaction's outbox appends.
        $this->assertSame(
            ['license.entitlement_granted', 'license.entitlement_granted'],
            $this->outbox->eventNames(),
        );

        $this->assertCount(2, $this->audit->targetIdsFor('license.entitlement_issued'));
    }

    public function testGrantedEntitlementCarriesFrozenPurchaseFacts(): void
    {
        $this->command()->issue(5);

        $entitlement = $this->entitlements->findByOrderItemId(101);

        $this->assertNotNull($entitlement);
        $this->assertSame(7, $entitlement->buyerId);
        $this->assertSame(5, $entitlement->orderId);
        $this->assertSame(201, $entitlement->productId);
        $this->assertSame(41, $entitlement->assetVersionId);
        $this->assertSame(EntitlementStatus::ACTIVE, $entitlement->status);

        $snapshot = $this->entitlements->snapshots[$entitlement->licenseSnapshotId] ?? null;

        $this->assertNotNull($snapshot);
        $this->assertSame('USD', $snapshot->currency);
        $this->assertSame(1250000, $snapshot->priceMinor);
        $this->assertSame('v1', $snapshot->templateVersion);
        $this->assertSame('Desktop Commercial', $snapshot->terms['name'] ?? null);
        $this->assertSame(11, $snapshot->licenseOptionId);
    }

    public function testDuplicateIssueIsIdempotentAndSkipsMarkFulfilled(): void
    {
        $this->command()->issue(5);

        $second = $this->command()->issue(5);

        $this->assertSame(0, $second, 'A fully replayed order grants nothing new.');
        $this->assertCount(2, $this->entitlements->rows, 'No duplicate entitlements (invariant 6).');
        $this->assertSame([5], $this->orderStatus->fulfilledOrderIds(), 'markFulfilled is skipped on replay.');
        $this->assertCount(2, $this->outbox->events, 'No duplicate grant events on replay.');
    }

    public function testUnknownOrderReturnsZeroWithoutTouchingTheOrderSeam(): void
    {
        $this->assertSame(0, $this->command()->issue(999));
        $this->assertSame([], $this->orderStatus->calls);
        $this->assertSame([], $this->entitlements->rows);
    }

    public function testNonPaidOrderReturnsZero(): void
    {
        $this->orders->add(6, 'FM-TEST-0600', 'pending_payment', 7, 'USD', [
            FakeOrderSnapshotQuery::item(111, 201, FakeOrderSnapshotQuery::licenseSnapshotPayload()),
        ]);

        $this->assertSame(0, $this->command()->issue(6));
        $this->assertSame([], $this->entitlements->rows);
    }

    public function testRefundedOrderNeverReissues(): void
    {
        // DEC-012 policy is TBD: refunded orders are skipped, never re-issued.
        $this->orders->add(7, 'FM-TEST-0700', 'refunded', 7, 'USD', [
            FakeOrderSnapshotQuery::item(121, 201, FakeOrderSnapshotQuery::licenseSnapshotPayload()),
        ]);

        $this->assertSame(0, $this->command()->issue(7));
        $this->assertSame([], $this->entitlements->rows);
    }

    public function testAlreadyFulfilledOrderReplayStillGrantsMissingItemsWithoutFailing(): void
    {
        // One item issued earlier; the order is 'fulfilled' and the frozen
        // Order seam throws InvalidTransitionException on markFulfilled
        // (self-transition). Issuance of the remaining item stands.
        $this->entitlements->insertWithSnapshot(
            \Modules\License\Domain\Entities\LicenseSnapshot::fromOrderItem(
                FakeOrderSnapshotQuery::item(101, 201, FakeOrderSnapshotQuery::licenseSnapshotPayload()),
                'USD',
            ),
            Entitlement::issue(7, 5, 101, 201, 41),
        );

        $this->orders->add(8, 'FM-TEST-0800', 'fulfilled', 7, 'USD', [
            FakeOrderSnapshotQuery::item(101, 201, FakeOrderSnapshotQuery::licenseSnapshotPayload()),
            FakeOrderSnapshotQuery::item(102, 202, FakeOrderSnapshotQuery::licenseSnapshotPayload()),
        ]);

        $this->orderStatus->rejectMarkFulfilled = true;

        $granted = $this->command()->issue(8);

        $this->assertSame(1, $granted, 'Only the missing item is granted.');
        $this->assertCount(2, $this->entitlements->rows);
        $this->assertSame([8], $this->orderStatus->fulfilledOrderIds(), 'markFulfilled attempted (logged, non-fatal).');
    }

    public function testItemWithoutLicenseSnapshotIsSkippedSafely(): void
    {
        $this->orders->add(9, 'FM-TEST-0900', 'paid', 7, 'USD', [
            FakeOrderSnapshotQuery::item(131, 201, []),
        ]);

        $this->assertSame(0, $this->command()->issue(9));
        $this->assertSame([], $this->entitlements->rows);
    }
}
