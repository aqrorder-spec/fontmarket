<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Application\DTO\RefundView;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\OrderNotPayable;
use Modules\Payment\Domain\Exceptions\RefundNotPossible;
use Modules\Payment\Domain\Exceptions\RetryClaimStale;
use Throwable;
use Common\Tx\AtomicTransaction;

/**
 * Refund processing use case (PAY-007: refund as a SEPARATE
 * transaction + ledger adjustment).
 *
 * handle() flow:
 *   1. resolve the order snapshot — a refund requires a paid-ish order
 *      (paid | partially_refunded); other states throw
 *      RefundNotPossible, a missing order OrderNotPayable;
 *   2. require the order's VERIFIED payment transaction (the refund
 *      moves money the provider actually captured — the original row
 *      is never rewritten or deleted);
 *   3. F-04 (financial P0 wave) — the SERIALIZED reservation boundary:
 *      ONE AtomicTransaction locks the payment-transaction row FOR
 *      UPDATE (the shared refund-cap anchor EVERY refund entry point
 *      uses — manual command, refund webhook, reconciliation),
 *      re-reads the cumulative refunded+reserved total INSIDE the
 *      boundary, enforces the cap (the new refund must fit the
 *      unrefunded remainder of the paid total), and inserts the
 *      refund row (status 'requested' = the RESERVATION) with the
 *      'finance.refund_requested' audit row — two concurrent refund
 *      operations can never both pass the remaining-balance check;
 *   4. call the provider OUTSIDE any DB transaction
 *      (gateway->refund on the original provider_txn_id); a transport
 *      failure leaves the reservation OPEN (the conservative posture:
 *      an ambiguous outcome — e.g. a timeout — never releases capacity;
 *      over-reservation is safe, under-reservation is not; a DEFINITIVE
 *      provider rejection releases through the 'rejected' terminal
 *      transition in step 6, and reconciliation/manual rejection can
 *      release exactly once);
 *   5. settle the refund row in a SECOND DB transaction:
 *        'processed' -> requested -> processed + processed_at +
 *          provider_refund_id + markRefundPartial/markRefundFull by
 *          amount vs paid total + finance.refund_processed outbox
 *          event + 'finance.refund_processed' audit row (a row already
 *          processed by a converging webhook settles as a no-op — one
 *          refund operation, one movement, never two rows);
 *        'approved'  -> requested -> approved +
 *          finance.refund_approved event + audit row (the money
 *          movement closes later through a refund_processed webhook);
 *        anything else -> requested -> rejected (terminal, audited —
 *          the reservation releases exactly once).
 *
 * Permission note (frozen-seam contract): the FINANCE_REFUNDS_PROCESS
 * permission check belongs to the CALLING surface — the future Admin
 * module (wave 6) gates its own endpoint; this internal command takes
 * the explicit actor id for the audit trail only. Do not call it from
 * an unauthenticated surface.
 *
 * Ledger seam (PAY-007 note): the ledger adjustment/reversal entry
 * itself is Finance module territory (wave 5) — Finance derives it from
 * the finance.refund_processed event payload; no module writes
 * another module's tables.
 *
 * P2-RR-07 (financial P2 follow-up, 2026-12-25; docs/plans/
 * 2026-12-25-financial-p2-rr07-rr09-remediation.md; ADR-0036): the
 * initial attempt now shares the retry lane's LOCAL ownership contract —
 * the reservation AND its initial lease identity (the SAME
 * RetryRefundOperation::LEASE_TTL_MINUTES TTL, the same opaque token
 * shape) commit inside the ONE reservation boundary, so no phase exists
 * where the reservation is visible but unowned; a retry worker meeting
 * that live initial lease answers typed already-in-progress with NO
 * provider call. The initial provider request ID is the SAME deterministic
 * key a retry derives (refund- + refundRef). Lease lifecycle: the
 * provider HTTP timeout (PayPal transport: connect 5 s / read 20 s) is
 * far inside the 15-minute TTL, so a request cannot legitimately outlive
 * the lease — ownership is not renewed; an expired initial lease is
 * reclaimable with a FRESH token and the late worker is fenced by the
 * finalizer's strict token equality (typed RetryClaimStale -> the honest
 * committed-state answer below, zero mutation). A PHP death between the
 * claim commit and the provider call leaves the lease to expire by TTL
 * (the retry lane reclaims); the write-once first_provider_request_at
 * never extends. On an ambiguous transport failure ONLY the attempt's
 * OWN token releases (releaseLeaseIfOwned CAS — a newer owner's token is
 * never cleared); a converging webhook remains independent of the lease
 * and its terminal state answers the initial worker's settle as the
 * canonical idempotent no-op.
 *
 * @covers PAY-007
 */
final class ProcessRefund
{
    /** Order states a refund may be initiated against (PRD §6.6). */
    private const REFUNDABLE_ORDER_STATUSES = ['paid', 'partially_refunded'];

    public function __construct(
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly RefundRepositoryInterface $refunds,
        private readonly FinalizeRefundOperation $finalizer,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws OrderNotPayable     order missing
     * @throws RefundNotPossible   not a refundable state / no verified transaction / amount out of bounds
     * @throws GatewayUnavailable  provider refund call failed
     */
    public function handle(int $actorUserId, int $orderId, int $amountMinor, string $reason): RefundView
    {
        // (1) Snapshot + refundable-state gate.
        $snapshot = $this->orderSnapshot->orderWithItems($orderId);

        if ($snapshot === null) {
            throw OrderNotPayable::forMissingOrder($orderId);
        }

        $order = $snapshot->order;
        $status = (string) ($order['status'] ?? '');

        if (! in_array($status, self::REFUNDABLE_ORDER_STATUSES, true)) {
            throw RefundNotPossible::forState($orderId, $status);
        }

        $paidTotalMinor = (int) ($order['total_minor'] ?? 0);

        // (2) Verified transaction precondition (PAY-007). The row read
        // here is ADVISORY (id + shape); the SERIALIZED re-read inside
        // the reservation boundary below is the authority.
        $transaction = $this->transactions->findVerifiedForOrder($orderId);

        if ($transaction === null) {
            throw RefundNotPossible::forMissingTransaction($orderId);
        }

        if ($amountMinor <= 0 || $amountMinor > $paidTotalMinor) {
            throw RefundNotPossible::forAmount($amountMinor, $paidTotalMinor);
        }

        $reason = $reason === '' ? null : substr($reason, 0, 191);

        // (3) F-04 — the SERIALIZED reservation boundary: lock the
        // payment-transaction row (the shared refund-cap anchor), re-read
        // the cumulative refunded+reserved total INSIDE, enforce the cap,
        // and insert the refund row (requested = the reservation) — all
        // inside ONE three-valued-commit transaction. Two concurrent
        // refund operations for the same payment serialize here: the
        // loser sees the winner's reservation in the re-read and is
        // refused — the cap can never be exceeded under concurrency.
        //
        // P1-RF-02 follow-up (retry & recovery): the reservation carries
        // first_provider_request_at = NOW, committed BEFORE the first
        // outbound provider call (spec §3.3 — the idempotency-key retention
        // window anchor; a retry never resets it; a crash between this
        // commit and the call only ever expires the window EARLY, which is
        // safe). Legacy rows predating this column are backfilled from
        // created_at by the migration — never from "now".
        $refund = Refund::request(
            refundRef: 'RF-' . OpaqueId::generate(),
            paymentTransactionId: (int) $transaction->id,
            orderId: $orderId,
            amountMinor: $amountMinor,
            currency: $transaction->currency,
            provider: $transaction->provider,
            reason: $reason,
            actorId: $actorUserId,
            firstProviderRequestAt: $this->clock->nowString(),
        );

        // (3b) P2-RR-07: the initial lease identity — generated BEFORE the
        // boundary so the reservation row and its OWNING claim commit as
        // ONE phase (the SAME TTL constant the retry lane claims under —
        // one ownership contract, never a second lease implementation).
        $leaseToken     = 'LEASE-' . OpaqueId::generate();
        $now            = $this->clock->nowString();
        $leaseExpiresAt = (new \DateTimeImmutable($now))
            ->modify(sprintf('+%d minutes', RetryRefundOperation::LEASE_TTL_MINUTES))
            ->format('Y-m-d H:i:s');

        $refundId = AtomicTransaction::run(
            'refunds#' . $refund->refundRef,
            function () use ($refund, $actorUserId, $orderId, $amountMinor, $transaction, $paidTotalMinor, $leaseToken, $now, $leaseExpiresAt): int {
                // The cap anchor: the payment transaction row, locked.
                $locked = $this->transactions->lockForUpdate((int) $transaction->id);

                if ($locked === null || $locked->statusValue() !== 'verified') {
                    throw RefundNotPossible::forMissingTransaction($orderId);
                }

                // The cumulative bound against the CANONICAL state:
                // every non-rejected refund row (requested | approved |
                // processed) is a reservation against the paid total —
                // a concurrent operation's uncommitted/committed row
                // is visible here because its writer held this same
                // anchor lock while inserting.
                $refundedMinor = $this->refunds->refundedTotalMinorFor((int) $transaction->id);

                if ($amountMinor + $refundedMinor > $paidTotalMinor) {
                    throw RefundNotPossible::forCumulativeOverRefund($amountMinor, $refundedMinor, $paidTotalMinor);
                }

                $insertedId = $this->refunds->insert($refund);

                // P2-RR-07 §2.3 #4/#5: the reservation and the initial lease
                // identity are ONE atomic phase — the deterministic operation
                // identity (refundRef-derived key, unchanged) and the
                // write-once first_provider_request_at ride the row (the
                // metadata write re-persists the SAME write-once value and
                // the SAME initial attempt count; only the lease columns
                // are new).
                $this->refunds->updateRetryMetadata(
                    $insertedId,
                    $refund->firstProviderRequestAt,
                    1,
                    $now,
                    $leaseToken,
                    $leaseExpiresAt,
                );

                $this->audit->record(
                    'finance.refund_requested',
                    'refund',
                    $insertedId,
                    [
                        'order_id'      => $orderId,
                        'refund_ref'    => $refund->refundRef,
                        'actor_id'      => $actorUserId,
                        'amount_minor'  => $amountMinor,
                        'currency'      => $transaction->currency,
                    ],
                );

                return $insertedId;
            },
        );

        // (5) Provider call OUTSIDE the DB transaction.
        // P1-RF-02 (financial P1 follow-up, Batch B): the reservation's
        // persisted refundRef rides the request — the adapter sends the
        // deterministic providerRequestId ("refund-" + refundRef, a
        // pure function of persisted state: any retry of THIS operation
        // re-derives the SAME key; two distinct operations never share
        // one) and the refundRef as the provider correlation field.
        try {
            $result = $this->gateway->refund(new RefundGatewayRequest(
                providerTxnId: (string) $transaction->providerTxnId,
                amountMinor: $amountMinor,
                currency: $transaction->currency,
                reason: $reason ?? 'refund',
                refundRef: $refund->refundRef,
                providerRequestId: RefundGatewayRequest::deriveProviderRequestId($refund->refundRef),
            ));
        } catch (Throwable $failure) {
            // The request stands 'requested' for manual reconciliation;
            // the provider call failure is surfaced, nothing rolled back
            // that was not already committed deliberately. The ambiguous
            // timeout posture (instruction §3.4 #9): the reservation stays
            // OPEN — the operator retries the EXACT operation (its key
            // re-derives from the persisted refundRef); after the
            // provider's retention window the refund-resource lookup /
            // manual reconciliation take over — never a NEW operation for
            // a lost response.
            //
            // P2-RR-07 §2.3 #9: the lease releases ONLY through the
            // token-guarded CAS below (a newer owner's token is never
            // cleared; a failed CAS leaves the lease to its TTL) so a
            // later retry can claim the operation again — the
            // write-once first_provider_request_at and the reservation
            // are untouched.
            $this->releaseLease($refundId, $leaseToken);

            throw GatewayUnavailable::forFailure($this->gateway->provider(), $failure->getMessage());
        }

        // (6) Settlement through THE canonical finalization path
        // (P1-RF-02 follow-up, WP-4): FinalizeRefundOperation owns the
        // F-04 lock order, the identity agreement, the guarded transition,
        // the order mutation, the outbox event, the audit row, and the
        // idempotent no-op when a CONVERGING webhook closed the row while
        // our provider call was in flight.
        //
        // P2-RR-07 §2.3 #8/#10: the initial attempt's OWNING lease token
        // rides the same finalization the retry workers use — the
        // finalizer's strict-equality fence (stored-NULL included) now
        // protects the initial lane too. A fenced late worker (its initial
        // lease expired and was reclaimed) answers the canonical committed
        // state with ZERO mutation below.
        try {
            return $this->settle($refundId, $refund, $transaction->id, $leaseToken, $result->refundId, $result->status);
        } catch (RetryClaimStale $stale) {
            return $this->answerFencedInitialAttempt($refund, $stale);
        }
    }

    /**
     * Settlement: delegates to the shared FinalizeRefundOperation — the
     * one canonical finalization every refund terminal transition flows
     * through (manual settle, webhook convergence, same-operation retry,
     * provider-resource recovery). A row already closed by a
     * CONVERGING refund webhook settles as a no-op — one refund
     * operation, one movement, never two rows.
     */
    private function settle(
        int $refundId,
        Refund $refund,
        int $paymentTransactionId,
        string $leaseToken,
        string $providerRefundId,
        string $gatewayStatus,
    ): RefundView {
        // P1-RF-02 follow-up: an UNKNOWN provider status (adapter answers
        // 'unresolved') is NOT a definitive rejection — the reservation
        // stays OPEN with the movement id anchored (a later recovery GETs
        // the exact resource); never a terminal guess (spec §3.2).
        if ($gatewayStatus === 'unresolved') {
            return $this->finalizer->anchorUnresolved(new FinalizeRefund(
                refundRef: $refund->refundRef,
                paymentTransactionId: $paymentTransactionId,
                providerRefundId: $providerRefundId,
                to: RefundStatus::REQUESTED,
                leaseToken: $leaseToken,
                origin: 'manual',
            ));
        }

        $to = match ($gatewayStatus) {
            'processed' => RefundStatus::PROCESSED,
            'approved'  => RefundStatus::APPROVED,
            default     => RefundStatus::REJECTED,
        };

        return $this->finalizer->finalize(new FinalizeRefund(
            refundRef: $refund->refundRef,
            paymentTransactionId: $paymentTransactionId,
            providerRefundId: $providerRefundId,
            to: $to,
            leaseToken: $leaseToken,
            origin: 'manual',
        ));
    }

    /**
     * P2-RR-07: the fenced LATE initial worker — its initial lease expired
     * and a NEWER claimant owns the open row (a converging webhook answers
     * the committed terminal view inside the finalizer's own idempotent
     * no-op and never reaches the fence; a webhook-approved open row the
     * webhook's finalizer already de-leased refuses here honestly). The
     * stale worker mutates NOTHING — no lease release with its stale
     * token, no status, no movement, no order, no audit, no outbox — and
     * the answer is the canonical row's committed state (terminal or
     * still-open alike: the operator's retry lane owns the convergence).
     */
    private function answerFencedInitialAttempt(Refund $refund, RetryClaimStale $stale): RefundView
    {
        $canonical = $this->refunds->findByReference($refund->refundRef);

        if ($canonical === null) {
            throw $stale;
        }

        log_message(
            'error',
            '[payment] the initial refund worker for {ref} was fenced ({msg}) — answering the committed open state; zero mutation from the stale worker.',
            ['ref' => $refund->refundRef, 'msg' => $stale->getMessage()],
        );

        return $this->viewOf($canonical);
    }

    private function viewOf(Refund $row): RefundView
    {
        return new RefundView(
            refundId: (int) $row->id,
            refundRef: $row->refundRef,
            orderId: (int) $row->orderId,
            amountMinor: $row->amountMinor,
            currency: $row->currency,
            status: $row->statusValue(),
            processedAt: $row->processedAt,
        );
    }

    /**
     * The token-guarded CAS release (P2-RR-07 — mirrors the retry lane's
     * releaseLease()): ONE short boundary whose conditional UPDATE matches
     * the stored token; a stale token changes nothing (the newer owner's
     * lease stands).
     */
    private function releaseLease(int $refundId, string $leaseToken): void
    {
        AtomicTransaction::run(
            'refunds#' . $refundId,
            function () use ($refundId, $leaseToken): void {
                $this->refunds->releaseLeaseIfOwned($refundId, $leaseToken);
            },
        );
    }
}
