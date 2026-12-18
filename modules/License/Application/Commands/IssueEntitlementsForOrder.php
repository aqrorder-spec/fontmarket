<?php

declare(strict_types=1);

namespace Modules\License\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\State\InvalidTransitionException;
use Common\Time\Clock;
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
        $db->transBegin();

        try {
            foreach ($snapshot->items as $item) {
                $orderItemId = (int) ($item['id'] ?? 0);

                if ($orderItemId <= 0) {
                    continue;
                }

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

            $db->transCommit();
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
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
