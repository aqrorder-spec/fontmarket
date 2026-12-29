<?php

declare(strict_types=1);

namespace Modules\Order\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Money\Money;
use Common\Persistence\UniqueKeyViolation;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Common\Tx\TransactionFailure;
use Modules\Order\Application\Contracts\PlaceOrderInterface;
use Modules\Order\Application\DTO\OrderCreationResult;
use Modules\Order\Application\DTO\PlaceOrderItemRequest;
use Modules\Order\Application\DTO\PlaceOrderRequest;
use Modules\Order\Domain\Contracts\OrderRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderStatusHistoryRepositoryInterface;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Entities\OrderItem;
use Modules\Order\Domain\Entities\OrderStatusHistory;
use Modules\Order\Domain\Events\OrderCreated;
use Modules\Order\Domain\Exceptions\OrderIdempotencyConflict;
use Modules\Order\Domain\Exceptions\OrderTotalsMismatch;
use Modules\Order\Domain\ValueObjects\OrderNumber;

/**
 * Order placement use case (PAY-001; CHK-003/CHK-004; PRD §7 invariants
 * 3/4) — implements the frozen cross-module seam PlaceOrderInterface.
 *
 * Flow:
 *   1. Ownership: the request-scoped actor must BE the buyer
 *      ($request->buyerId comes from the Checkout module's session, never
 *      client input). Admin placing an order FOR a buyer is NOT an MVP
 *      flow — ownership only, documented here because the frozen seam
 *      signature carries no ActorContext parameter; the actor snapshot is
 *      resolved per request via service('actorContext'). The primary gate
 *      (CHECKOUT_EXECUTE + cart ownership) lives in the Checkout use case.
 *   2. Arithmetic re-validation of the server-computed snapshot
 *      (OrderTotalsMismatch on any inconsistency — defense-in-depth,
 *      invariant 4).
 *   3. Idempotency: a known idempotency key REPLAYS the original creation
 *      result (no second order — CHK-004). PM1-ORD-01 remediation
 *      (2026-12-28): a LOSING writer of the placement race — a concurrent
 *      confirm that also missed the pre-check and lost the
 *      UNIQUE(idempotency_key) insert — surfaces the SAME graceful
 *      replay instead of an unbounded database failure (both CI4
 *      shapes: the thrown duplicate on transException lanes, and the
 *      typed TransactionFailure::silentFailure of the default
 *      production posture — a failed statement inside the boundary
 *      flags transStatus and AtomicTransaction never commits a flagged
 *      boundary).
 *   4. One three-valued-commit transaction (AtomicTransaction — audit
 *      TXN-001, wave 3): insert order + items + initial history row,
 *      append OrderCreated to the outbox INSIDE the transaction
 *      (invariant 15), audit the placement, commit.
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
final class PlaceOrder implements PlaceOrderInterface
{
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderStatusHistoryRepositoryInterface $histories,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor does not own the placement
     * @throws OrderTotalsMismatch         arithmetic validation failed
     * @throws OrderIdempotencyConflict     the key belongs to a DIFFERENT order (PM5-PRO-02)
     */
    public function place(PlaceOrderRequest $request): OrderCreationResult
    {
        $this->assertOwnership($request->buyerId);

        // (1) Invariant 4 defense-in-depth: re-validate the totals the
        // Checkout module computed before anything is persisted.
        $this->validateTotals($request);

        // (2) Idempotent replay (CHK-004): return the ORIGINAL result.
        $existing = $this->orders->findByIdempotencyKey($request->idempotencyKey);

        if ($existing !== null) {
            // PM5-REM-01 (PM-AUD-05 PM5-PRO-02): the replay is payload-aware.
            // The key is the checkout session's, so a replay that carries a
            // DIFFERENT buyer or different money is not a retry of the same
            // order (the coupon was removed between attempts; another buyer's
            // key) — answering it with the original would hand back a
            // discounted order or another buyer's order number.
            if (
                $existing->buyerId !== $request->buyerId
                || $existing->currency !== $request->currency
                || $existing->subtotalMinor !== $request->subtotalMinor
                || $existing->discountMinor !== $request->discountMinor
                || $existing->totalMinor !== $request->totalMinor
            ) {
                log_message('error', '[order] idempotent replay refused for key {key}: payload differs from order {id}.', [
                    'key' => $request->idempotencyKey,
                    'id'  => $existing->id,
                ]);

                throw OrderIdempotencyConflict::forKey($request->idempotencyKey);
            }

            log_message('info', '[order] idempotent replay for key {key} (order {id}).', [
                'key' => $request->idempotencyKey,
                'id'  => $existing->id,
            ]);

            return new OrderCreationResult(
                (int) $existing->id,
                $existing->orderNumber,
                $existing->statusValue(),
                true,
            );
        }

        // (3) Server-minted public reference.
        $orderNumber = OrderNumber::generate();
        $placedAt    = $this->clock->nowString();

        $order = Order::place(
            $orderNumber->value,
            $request->buyerId,
            $request->currency,
            $request->subtotalMinor,
            $request->discountMinor,
            $request->feeMinor,
            $request->taxMinor,
            $request->totalMinor,
            $request->idempotencyKey,
            $placedAt,
            $request->couponSnapshot !== null
                ? json_encode($request->couponSnapshot, JSON_THROW_ON_ERROR)
                : null,
        );

        $items = array_map(
            static fn (PlaceOrderItemRequest $item): OrderItem
                => OrderItem::fromPlacementRow(0, $item->toArray()),
            $request->items,
        );

        // (4/5) Order + items + initial history row + outbox event in ONE
        // three-valued-commit database transaction (repository insert is
        // transaction-aware and nests safely inside this boundary).
        // PM1-ORD-01 (2026-12-28): the losing writer of the placement
        // race translates its failure into the graceful replay — the
        // duplicate-key catch narrows to UNIQUE violations on the orders
        // table (the classifier's discipline), and every candidate is
        // VERIFIED by the idempotency re-read before it answers as a
        // replay; anything else propagates unchanged (fail-closed).
        try {
            return AtomicTransaction::run(
                'orders#' . $orderNumber->value,
                function () use ($request, $order, $items, $orderNumber): OrderCreationResult {
                    $orderId = $this->orders->insert($order, $items);

                    // Initial history row: from = NULL, to = pending_payment.
                    $this->histories->append(OrderStatusHistory::placement($orderId, $request->buyerId));

                    // Outbox append BEFORE commit — same transaction (invariant 15).
                    $this->outbox->append(new OrderCreated(
                        $orderId,
                        $request->buyerId,
                        $request->currency,
                        $request->totalMinor,
                    ));

                    $this->audit->record(
                        'order.placed',
                        'order',
                        $orderId,
                        [
                            'order_number'  => $orderNumber->value,
                            'buyer_id'      => $request->buyerId,
                            'currency'      => $request->currency,
                            'total_minor'   => $request->totalMinor,
                            'item_count'    => count($request->items),
                            'coupon_code'  => $request->couponSnapshot['code'] ?? null,
                        ],
                    );

                    // (6) Fresh creation result.
                    return new OrderCreationResult(
                        $orderId,
                        $orderNumber->value,
                        $order->statusValue(),
                        false,
                    );
                },
            );
        } catch (DatabaseException $collision) {
            if (! UniqueKeyViolation::onTable($collision, 'orders')) {
                throw $collision;
            }

            $replay = $this->replayForRacedKey($request);

            if ($replay === null) {
                throw $collision;
            }

            return $replay;
        } catch (TransactionFailure $silent) {
            // The default posture (no transException): the raced INSERT
            // fails silently inside the boundary and AtomicTransaction
            // surfaces it as the typed silent-failure — no driver
            // classification is possible there, so the idempotency
            // re-read itself is the verifier.
            $replay = $this->replayForRacedKey($request);

            if ($replay === null) {
                throw $silent;
            }

            return $replay;
        }
    }

    /**
     * PM1-ORD-01: the racing winner's row for OUR idempotency key, as the
     * graceful replay result — or null when the key resolves to no order
     * (the failure was not this placement's raced duplicate; the caller
     * rethrows the original failure — never a silent fallback).
     */
    private function replayForRacedKey(PlaceOrderRequest $request): ?OrderCreationResult
    {
        $existing = $this->orders->findByIdempotencyKey($request->idempotencyKey);

        if ($existing === null) {
            return null;
        }

        log_message('info', '[order] placement race lost for key {key}; replaying order {id}.', [
            'key' => $request->idempotencyKey,
            'id'  => $existing->id,
        ]);

        return new OrderCreationResult(
            (int) $existing->id,
            $existing->orderNumber,
            $existing->statusValue(),
            true,
        );
    }

    /**
     * Ownership-only enforcement: the actor must BE the buyer. Guests and
     * mismatched actors are denied; the Checkout module owns the
     * CHECKOUT_EXECUTE permission gate for the flow that builds the request.
     */
    private function assertOwnership(int $buyerId): void
    {
        $actor = service('actorContext');

        if ($actor instanceof ActorContext) {
            Authorizer::forActor($actor)->requireOwnership($buyerId);

            return;
        }

        // No request-scoped actor bound (bare CLI/queue context): the
        // placement seam refuses to run — checkout placement is a
        // session-scoped buyer action in the MVP.
        throw AuthorizationDeniedException::forResource(null);
    }

    /**
     * Full arithmetic re-validation of the placement payload (invariant 4).
     *
     * @throws OrderTotalsMismatch
     */
    private function validateTotals(PlaceOrderRequest $request): void
    {
        if ($request->items === []) {
            throw OrderTotalsMismatch::emptyItems();
        }

        foreach ([
            'subtotal_minor' => $request->subtotalMinor,
            'discount_minor' => $request->discountMinor,
            'fee_minor'      => $request->feeMinor,
            'tax_minor'      => $request->taxMinor,
            'total_minor'    => $request->totalMinor,
        ] as $field => $value) {
            if ($value < 0) {
                throw OrderTotalsMismatch::negativeAmount($field, $value);
            }
        }

        // Money floor: currency shape + non-negative minors (shared kernel)
        // PLUS the marketplace currency allowlist (owner decision
        // 2026-12-22: IDR/USD) — the persisted order currency is gated
        // server-side at placement, never trusted from the client.
        try {
            \Common\Money\SupportedCurrencies::assertSupported($request->currency);
            Money::fromMinor($request->subtotalMinor, $request->currency);
            Money::fromMinor($request->totalMinor, $request->currency);
        } catch (\InvalidArgumentException $exception) {
            throw OrderTotalsMismatch::unusableMoney($exception->getMessage());
        }

        $grossSum = 0;

        foreach ($request->items as $index => $item) {
            if ($item->quantity < 1) {
                throw OrderTotalsMismatch::quantity($index, $item->quantity);
            }

            foreach ([
                'unit_price_minor' => $item->unitPriceMinor,
                'discount_minor'   => $item->discountMinor,
                'fee_minor'        => $item->feeMinor,
                'total_minor'      => $item->totalMinor,
            ] as $field => $value) {
                if ($value < 0) {
                    throw OrderTotalsMismatch::negativeAmount(sprintf('items.%d.%s', $index, $field), $value);
                }
            }

            $expectedLineTotal = ($item->unitPriceMinor - $item->discountMinor + $item->feeMinor) * $item->quantity;

            if ($expectedLineTotal !== $item->totalMinor) {
                throw OrderTotalsMismatch::lineTotal(
                    $index,
                    $item->unitPriceMinor,
                    $item->discountMinor,
                    $item->feeMinor,
                    $item->quantity,
                    $item->totalMinor,
                );
            }

            $grossSum += $item->unitPriceMinor * $item->quantity;
        }

        if ($grossSum !== $request->subtotalMinor) {
            throw OrderTotalsMismatch::subtotal($grossSum, $request->subtotalMinor);
        }

        $expectedTotal = $request->subtotalMinor - $request->discountMinor + $request->feeMinor + $request->taxMinor;

        if ($expectedTotal !== $request->totalMinor) {
            throw OrderTotalsMismatch::orderTotal(
                $request->subtotalMinor,
                $request->discountMinor,
                $request->feeMinor,
                $request->taxMinor,
                $request->totalMinor,
            );
        }
    }
}
