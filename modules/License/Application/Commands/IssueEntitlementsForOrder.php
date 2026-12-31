<?php

declare(strict_types=1);

namespace Modules\License\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Tx\TransactionFailure;
use Common\Contracts\OutboxInterface;
use Common\Persistence\UniqueKeyViolation;
use Common\State\InvalidTransitionException;
use Common\Time\Clock;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\License\Domain\Contracts\EntitlementRepositoryInterface;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\License\Domain\Events\LicenseEntitlementGranted;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Throwable;

/**
 * Issue entitlements for one paid order (LIC-003; invariant 7: entitlement
 * only after valid payment state + order commit).
 *
 * Flow: read the frozen OrderSnapshot -> verify the order is in a
 * paid-ish, not-refunded state -> per item, skip when an entitlement
 * already exists (idempotent, invariant 6) -> insert the license_snapshot +
 * entitlement pair and append license.entitlement_granted outbox events
 * inside ONE transaction -> after commit, mark the order fulfilled
 * (paid -> fulfilled; an already-fulfilled order is logged, never a
 * failure).
 *
 * Trigger paths: the 'order.paid' subscription (post-commit OutboxProcessor
 * replay — null-snapshot and duplicate cases are normal, not errors) and
 * the manual `spark license:issue-entitlements {orderId}` retry.
 *
 * PM2-LIC-01 (2026-12-28): those two trigger paths can RACE the same
 * order (the outbox's claim-with-lease protects event-vs-event ONLY,
 * never event-vs-manual), so the per-item check-then-insert translates
 * the racing duplicate into the SKIP semantics the pre-check already
 * implements — both CI4 failure shapes (the thrown DatabaseException
 * classified through UniqueKeyViolation, and the silent insertID-0
 * guard RuntimeException): roll the poisoned boundary back, VERIFY by
 * the findByOrderItemId re-read, restart the batch in a FRESH boundary
 * (transBegin + resetTransStatus — the PM1-CART-01 convergence
 * discipline). Bounded restarts; every unverified candidate rethrows
 * (fail-closed — the classifier's own verify-after-catch rule).
 *
 * Statuses that issue: paid | fulfilled | completed. Refunded/disputed
 * states never (re-)issue: refund-driven revocation is policy TBD (DEC-012)
 * — re-issuing after a refund is explicitly skipped and documented, not
 * invented.
 *
 * @covers LIC-003
 */
final class IssueEntitlementsForOrder
{
    /**
     * Order statuses that entitle issuance (paid mainline + the two later
     * post-paid states; refunded/partially_refunded/disputed deliberately
     * absent — see class docblock).
     */
    private const ISSUING_STATUSES = ['paid', 'fulfilled', 'completed'];

    /**
     * PM2-LIC-01: the raced-restart cap. Two drivers converge on the first
     * restart (the winner's whole batch commits atomically, so the
     * restart's pre-check skips every raced item); a third concurrent
     * driver costs one more. Beyond the cap the original failure stands —
     * fail-closed, never a silent swallow.
     */
    private const MAX_RACED_RESTARTS = 2;

    public function __construct(
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
        private readonly OrderStatusMutationInterface $orderStatus,
        private readonly EntitlementRepositoryInterface $entitlements,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return int number of entitlements granted by THIS run (idempotent:
     *              a fully replayed order returns 0)
     */
    public function issue(int $orderId): int
    {
        $snapshot = $this->orderSnapshot->orderWithItems($orderId);

        if ($snapshot === null) {
            // Order may pre-date part 3 or the event may replay before the
            // Order module lands; post-commit replays stay safe/idempotent.
            log_message('info', '[license] order #{id} not found; no entitlements issued.', ['id' => $orderId]);

            return 0;
        }

        $order  = $snapshot->order;
        $status = (string) ($order['status'] ?? '');

        if (! in_array($status, self::ISSUING_STATUSES, true)) {
            // Not paid (or refunded/disputed): never issue. DEC-012 TBD.
            log_message(
                'info',
                '[license] order #{id} status "{status}" is not an issuing state; no entitlements issued.',
                ['id' => $orderId, 'status' => $status],
            );

            return 0;
        }

        $buyerId = (int) ($order['buyer_id'] ?? 0);
        $currency = (string) ($order['currency'] ?? '');

        $granted = 0;
        $db      = db_connect();

        $attempt = 0;

        while (true) {
            $attempt++;

            $db->transBegin();

            // The fresh boundary starts from a clean status flag — the
            // poison stays with the rolled-back boundary above (the
            // PM1-CART-01 convergence discipline; transCommit here is the
            // raw primitive, but the reset keeps the boundary honest for
            // every wrapper that joins it).
            $db->resetTransStatus();

            // The order item whose insert failed THIS attempt (the raced
            // duplicate's verify anchor — 0 means the failure predates the
            // loop, which the rethrow discipline handles).
            $racingItem = 0;

            try {
                $granted = 0;

                foreach ($snapshot->items as $item) {
                    $orderItemId = (int) ($item['id'] ?? 0);

                    if ($orderItemId <= 0) {
                        continue;
                    }

                    $racingItem = $orderItemId;

                    // Idempotency guard (invariant 6): one entitlement per item.
                    if ($this->entitlements->findByOrderItemId($orderItemId) !== null) {
                        continue;
                    }

                    try {
                        $licenseSnapshot = LicenseSnapshot::fromOrderItem($item, $currency);
                    } catch (\InvalidArgumentException $invalidItem) {
                        // LIC-002 basis missing on this item (data-integrity
                        // anomaly): skip the item, log for reconciliation, and
                        // keep issuing the rest — the 'order.paid' handler must
                        // never break and the manual retry re-attempts it.
                        log_message(
                            'error',
                            '[license] order item #{itemId} carries no license_snapshot ({msg}); skipped.',
                            ['itemId' => $orderItemId, 'msg' => $invalidItem->getMessage()],
                        );

                        continue;
                    }

                    $entitlement = Entitlement::issue(
                        buyerId: $buyerId,
                        orderId: $orderId,
                        orderItemId: $orderItemId,
                        productId: (int) ($item['product_id'] ?? 0),
                        assetVersionId: isset($item['asset_version_id']) && $item['asset_version_id'] !== null
                            ? (int) $item['asset_version_id']
                            : null,
                    );

                    $entitlementId = $this->entitlements->insertWithSnapshot($licenseSnapshot, $entitlement);

                    // Event append + audit row share the issuance transaction
                    // (invariant 15; grant never publishes when the insert rolls back).
                    $this->outbox->append(new LicenseEntitlementGranted(
                        $entitlementId,
                        $orderId,
                        $buyerId,
                        (int) ($item['product_id'] ?? 0),
                        $this->clock->now(),
                    ));

                    $this->audit->record(
                        'license.entitlement_issued',
                        'entitlement',
                        $entitlementId,
                        [
                            'order_id'   => $orderId,
                            'order_item_id' => $orderItemId,
                            'buyer_id'   => $buyerId,
                            'product_id' => (int) ($item['product_id'] ?? 0),
                        ],
                    );

                    $granted++;
                }

                // PM-RIDER-02 (PM3-CAT-08): the fail-closed floor — this
                // command keeps its deliberate bounded-restart structure
                // (the raced-duplicate translation), so the bare primitive
                // gains the guard the class was missing: a silently failed
                // statement can never commit through transCommit.
                if ($db->transStatus() === false) {
                    $db->transRollback();

                    throw TransactionFailure::silentFailure(
                        'license.issuance#' . $orderId,
                    );
                }

                $db->transCommit();

                break;
            } catch (TransactionFailure $poisoned) {
                // A poisoned boundary is NEVER a raced duplicate — the
                // rollback already happened; fail closed with the typed
                // failure instead of entering the restart arms.
                throw $poisoned;
            } catch (DatabaseException $collision) {
                $db->transRollback();

                if (
                    $attempt > self::MAX_RACED_RESTARTS
                    || ! $this->isIssuanceDuplicate($collision)
                    || $this->entitlements->findByOrderItemId($racingItem) === null
                ) {
                    // Fail-closed: a non-duplicate failure, an exhausted
                    // restart budget, or a duplicate SIGNAL whose item
                    // verifies to no committed row — the original failure
                    // stands (the classifier's verify-after-catch rule).
                    throw $collision;
                }

                log_message(
                    'info',
                    '[license] order #{id} issuance raced a duplicate writer on item #{itemId}; restarting the batch (attempt {attempt}/{max}).',
                    ['id' => $orderId, 'itemId' => $racingItem, 'attempt' => $attempt, 'max' => self::MAX_RACED_RESTARTS],
                );
            } catch (\RuntimeException $guard) {
                $db->transRollback();

                if (
                    $attempt > self::MAX_RACED_RESTARTS
                    || $this->entitlements->findByOrderItemId($racingItem) === null
                ) {
                    // The default production/child posture: the raced
                    // INSERT fails silently (insertID 0) and surfaces as
                    // the repository's guard — no driver classification
                    // exists there, so the verify-by-re-read IS the only
                    // discriminator (fail-closed on a miss).
                    throw $guard;
                }

                log_message(
                    'info',
                    '[license] order #{id} issuance hit a silent insert failure on item #{itemId}; verifying and restarting (attempt {attempt}/{max}).',
                    ['id' => $orderId, 'itemId' => $racingItem, 'attempt' => $attempt, 'max' => self::MAX_RACED_RESTARTS],
                );
            }
        }

        if ($granted === 0) {
            // Every item already carried an entitlement: replay, not issuance.
            log_message(
                'info',
                '[license] order #{id} already fully issued; markFulfilled skipped.',
                ['id' => $orderId],
            );

            return 0;
        }

        $this->markOrderFulfilled($orderId);

        return $granted;
    }

    /**
     * PM2-LIC-01: is this failure a raced duplicate on the issuance's two
     * UNIQUE anchors (entitlements or license_snapshots — both keyed on
     * order_item_id, so a winner's committed pair fires either shape)?
     * The SIGNAL only — the caller verifies by the re-read.
     */
    private function isIssuanceDuplicate(DatabaseException $failure): bool
    {
        return UniqueKeyViolation::onTable($failure, 'entitlements')
            || UniqueKeyViolation::onTable($failure, 'license_snapshots');
    }

    /**
     * paid -> fulfilled AFTER the issuance transaction committed. A replay
     * against an already-fulfilled/completed order throws
     * InvalidTransitionException from the frozen Order seam — that is the
     * "already fulfilled" case and is logged, never a issuance failure.
     * Any other seam failure is logged too: issuance itself already
     * committed and must not be unwound by a fulfillment-marking hiccup
     * (manual `spark license:issue-entitlements` retry reconciles).
     */
    private function markOrderFulfilled(int $orderId): void
    {
        try {
            $this->orderStatus->markFulfilled($orderId);
        } catch (InvalidTransitionException $exception) {
            log_message(
                'info',
                '[license] order #{id} already past paid ({msg}); issuance stands.',
                ['id' => $orderId, 'msg' => $exception->getMessage()],
            );
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[license] markFulfilled failed for order #{id}: {msg} (issuance stands; retry via spark license:issue-entitlements).',
                ['id' => $orderId, 'msg' => $failure->getMessage()],
            );
        }
    }
}
