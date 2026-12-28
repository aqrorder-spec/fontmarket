<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\License;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\License\Application\Commands\IssueEntitlementsForOrder;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Tests\Support\License\FakeOrderSnapshotQuery;
use Tests\Support\License\FakeOrderStatusMutation;
use Tests\Support\License\FixedClock;
use Tests\Support\License\InMemoryEntitlementRepository;
use Tests\Support\License\SpyAuditWriter;
use Tests\Support\License\SpyOutbox;
use Tests\Support\TestCase;

/**
 * PM2-LIC-01 remediation lane (PM-AUD-02 finding, 2026-12-28): the issuance
 * idempotency is check-then-insert per item — a manual retry racing the
 * outbox replay makes the loser's insert die on entitlements
 * UNIQUE(order_item_id) and roll back the WHOLE batch with a raw failure
 * (the claim-with-lease protects event-vs-event ONLY, never
 * event-vs-manual).
 *
 * This lane simulates the LOSING writer's exact interleaving at the
 * repository seam (the house "stale read double" pattern — the
 * RacingOrderRepository precedent): the pre-check reads STALE null while a
 * committed winner row exists; the insert then dies with BOTH CI4 failure
 * shapes — the driver-shaped duplicate-key DatabaseException (the
 * transException/test posture) and the repository's silent-posture
 * insert-guard RuntimeException (the production/child default). The
 * issuance command must TRANSLATE the raced duplicate into the SKIP
 * semantics the pre-check already implements — roll the poisoned boundary
 * back, verify by the findByOrderItemId re-read, restart the batch in a
 * FRESH boundary, granted counting only fresh rows — never a raw failure,
 * never a rolled-back winner.
 *
 * The racing double SUBCLASSES the shared in-memory fake (never declares
 * the interface's own method signatures) so the conditional-contract
 * change riding the same batch's GREEN half cannot break this lane.
 *
 * RED against the 2026-12-28 baseline: the raw DatabaseException (thrown
 * arm) / RuntimeException (silent arm) propagates out of issue() — that
 * failure IS the finding.
 *
 * @covers PM2-LIC-01
 */
final class IssueEntitlementsDuplicateTranslationTest extends TestCase
{
    private FakeOrderSnapshotQuery $orders;
    private FakeOrderStatusMutation $orderStatus;
    private SpyOutbox $outbox;
    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders = new FakeOrderSnapshotQuery(5, 'FM-TEST-0500', 'paid', 7, 'USD', [
            FakeOrderSnapshotQuery::item(101, 201, FakeOrderSnapshotQuery::licenseSnapshotPayload()),
            FakeOrderSnapshotQuery::item(102, 202, FakeOrderSnapshotQuery::licenseSnapshotPayload(2, 'v1')),
        ]);
        $this->orderStatus = new FakeOrderStatusMutation();
        $this->outbox      = new SpyOutbox();
        $this->audit       = new SpyAuditWriter();
    }

    private function command(InMemoryEntitlementRepository $entitlements): IssueEntitlementsForOrder
    {
        return new IssueEntitlementsForOrder(
            $this->orders,
            $this->orderStatus,
            $entitlements,
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    // ----------------------------------------------------------------
    // The losing writer's interleaving (the remediation's target)
    // ----------------------------------------------------------------

    public function testRacedDuplicateInsertTranslatesToTheSkipSemantics(): void
    {
        // The thrown (transException) shape: the winner committed BOTH
        // items; the loser's first insert dies on the UNIQUE.
        $entitlements = new RacingEntitlementRepository([101, 102]);
        $entitlements->throwOnInsert = 'SQLite UNIQUE constraint failed: entitlements.order_item_id';

        $granted = $this->command($entitlements)->issue(5);

        $this->assertSame(0, $granted, 'The losing writer skips the winner\'s items — the replay answer.');
        $this->assertCount(2, $entitlements->rows, 'Exactly the winner\'s two entitlements exist (invariant 6).');
        $this->assertSame([], $this->outbox->events, 'The loser\'s run publishes nothing (the winner already did).');
        $this->assertSame([], $this->orderStatus->fulfilledOrderIds(), 'granted === 0 skips markFulfilled.');
    }

    public function testRacedDuplicateRestartsTheBatchAndGrantsOnlyFreshItems(): void
    {
        // The partial-winner interleaving: only item 101 was raced; the
        // loser's restart must SKIP 101 and still GRANT 102 (the
        // "continue with the remaining items" semantics).
        $entitlements = new RacingEntitlementRepository([101]);
        $entitlements->throwOnInsert = 'SQLite UNIQUE constraint failed: license_snapshots.order_item_id';

        $granted = $this->command($entitlements)->issue(5);

        $this->assertSame(1, $granted, 'Only the fresh item counts as granted.');
        $this->assertCount(2, $entitlements->rows, 'The winner\'s 101 + the loser\'s 102 — never a duplicate.');
        $this->assertNotNull($entitlements->findByOrderItemId(101));
        $this->assertNotNull($entitlements->findByOrderItemId(102));
        $this->assertSame([5], $this->orderStatus->fulfilledOrderIds(), 'The granted batch still marks fulfilled.');
        $this->assertCount(1, $this->outbox->events, 'Exactly the fresh item\'s grant event.');
    }

    public function testRacedSilentInsertGuardTranslatesToTheSkipSemantics(): void
    {
        // The default production/child posture: the raced INSERT fails
        // SILENTLY (insertID 0) and the repository's guard throws the
        // plain RuntimeException — no driver classification exists there,
        // the verify-by-re-read is the ONLY discriminator.
        $entitlements = new RacingEntitlementRepository([101, 102]);
        $entitlements->silentGuardMessage = 'entitlements insert failed; issuance transaction rolled back.';

        $granted = $this->command($entitlements)->issue(5);

        $this->assertSame(0, $granted, 'The silent-posture loser also converges on the replay answer.');
        $this->assertCount(2, $entitlements->rows);
        $this->assertSame([], $this->outbox->events);
    }

    // ----------------------------------------------------------------
    // Fail-closed control arms (correct on BOTH old and new code)
    // ----------------------------------------------------------------

    public function testNonDuplicateInsertFailuresStillPropagateUnchanged(): void
    {
        $entitlements = new RacingEntitlementRepository([101, 102]);
        $entitlements->throwOnInsert = 'SQLite FOREIGN KEY constraint failed';

        $this->expectException(DatabaseException::class);

        $this->command($entitlements)->issue(5);
    }

    public function testDuplicateSignalWithoutAVerifiableEntitlementPropagates(): void
    {
        // A duplicate-shaped violation whose item resolves to NO committed
        // entitlement (the classifier's discipline: a hit is only the
        // SIGNAL; the row must be verified after the catch) — the
        // failure must NOT be silently swallowed as a skip.
        $entitlements = new RacingEntitlementRepository([]);
        $entitlements->throwOnInsert = 'SQLite UNIQUE constraint failed: entitlements.order_item_id';

        $this->expectException(DatabaseException::class);

        $this->command($entitlements)->issue(5);
    }
}

/**
 * Stale-read racing double (test infrastructure only): SUBCLASSES the
 * shared in-memory fake so no interface signature is re-declared (the
 * GREEN half's conditional-contract change cannot break this double).
 *
 * Pre-seeds the COMMITTED winner's entitlements for the given order item
 * ids; the FIRST findByOrderItemId read deliberately answers STALE null
 * (the loser's race window — every later read is truthful); the FIRST
 * insertWithSnapshot call fires the scripted failure shape (driver-shaped
 * DatabaseException, or the silent-posture guard RuntimeException);
 * every later insert delegates normally.
 */
final class RacingEntitlementRepository extends InMemoryEntitlementRepository
{
    private bool $staleWindowOpen = true;

    private bool $insertArmed = true;

    /** Scripted insert failure message thrown as the driver-shaped DatabaseException. */
    public ?string $throwOnInsert = null;

    /** Scripted insert failure thrown as the repository's silent-posture guard. */
    public ?string $silentGuardMessage = null;

    /**
     * @param list<int> $winnerItemIds the committed winner's order item ids
     */
    public function __construct(array $winnerItemIds)
    {
        foreach ($winnerItemIds as $itemId) {
            $productId = $itemId + 100;

            parent::insertWithSnapshot(
                LicenseSnapshot::fromOrderItem([
                    'id'                 => $itemId,
                    'product_id'         => $productId,
                    'license_option_id'  => 11,
                    'unit_price_minor'   => 1250000,
                    'license_snapshot'   => FakeOrderSnapshotQuery::licenseSnapshotPayload(),
                ], 'USD'),
                Entitlement::issue(7, 5, $itemId, $productId, 41),
            );
        }
    }

    public function findByOrderItemId(int $orderItemId): ?Entitlement
    {
        if ($this->staleWindowOpen) {
            // The losing writer's race window: the winner committed, but
            // this read still answers the pre-race null.
            $this->staleWindowOpen = false;

            return null;
        }

        return parent::findByOrderItemId($orderItemId);
    }

    public function insertWithSnapshot(LicenseSnapshot $snapshot, Entitlement $entitlement): int
    {
        if ($this->insertArmed) {
            $this->insertArmed = false;

            if ($this->throwOnInsert !== null) {
                throw new DatabaseException($this->throwOnInsert);
            }

            if ($this->silentGuardMessage !== null) {
                throw new \RuntimeException($this->silentGuardMessage);
            }
        }

        return parent::insertWithSnapshot($snapshot, $entitlement);
    }
}
