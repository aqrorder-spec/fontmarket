<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Application\DTO\RefundView;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentWebhookEventRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Events\RefundApproved;
use Modules\Payment\Domain\Events\RefundProcessed;
use Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch;
use Modules\Payment\Domain\Exceptions\RetryClaimStale;
use Modules\Payment\Domain\Services\RefundRecoveryVerdict;

/**
 * THE canonical refund finalization path (P1-RF-02 follow-up — retry &
 * recovery; WP-4): ONE cohesive application service every refund
 * terminal transition flows through — the original manual settle
 * (ProcessRefund), the webhook convergence (ProcessWebhook), the
 * same-operation retry, and the provider-resource recovery.
 *
 * It enforces, inside ONE AtomicTransaction boundary:
 *   1. F-04 anchor ORDER: the payment-transaction row locks FIRST (the
 *      refund-cap anchor every entry point serializes behind), then —
 *      when a webhook drive is in flight — the webhook-event row, then
 *      the refund reservation row by its exact public reference.
 *      No other lock order exists in any refund lane (no cycles).
 *   2. EXACT identity agreement before any write: the persisted
 *      reservation's provider, payment transaction, (when known) its
 *      recorded provider movement id, amount and currency — plus the
 *      caller's verified amounts and (when present) the movement's
 *      original capture against the locked transaction. A disagreement
 *      throws RefundCorrelationMismatch — NEVER a mutation, NEVER an
 *      amount-only acceptance.
 *   3. Idempotent no-op: a reservation already terminal answers the
 *      COMMITTED view (a converging webhook / racing worker settles
 *      nothing twice).
 *   4. Retry fencing: a still-open row carrying a DIFFERENT lease token
 *      than the finalizing worker's refuses the stale claim
 *      (RetryClaimStale) — a late worker can never overwrite a newer
 *      claim or result (invariant 13).
 *   5. Allowed transitions only: requested|approved → processed|
 *      approved|rejected through TransitionGuard; a webhook replay or
 *      retry duplicate never re-runs the effects.
 *   6. ONE order mutation (full/partial judged against the LOCKED
 *      transaction's captured amount), ONE outbox event
 *      (finance.refund_processed | finance.refund_approved — at most
 *      once per operation), ONE audit row, and the lease release —
 *      all committed together (three-valued commit).
 *   7. Finance receives the operation's own refund_ref — ADR-0032's
 *      per-operation ledger source identity preserved.
 *   8. P1-FIN-RR-03 (case lifecycle): a TERMINAL transition resolves
 *      the operation's OPEN recovery case in the SAME commit — the
 *      refund and the case can never diverge (processed→processed,
 *      rejected→rejected; approved keeps the case open). The
 *      already-terminal no-op branch refuses a CONTRADICTING verdict
 *      (typed terminal-conflict) and heals any legacy OPEN case whose
 *      committed verdict matches. The first committed decision wins
 *      (conditional resolve-if-open); a late caller never overwrites
 *      it. P1-FIN-RR-06: a RESOLVED case whose persisted verdict
 *      disagrees with the terminal refund (either direction) is a typed
 *      integrity conflict — never an idempotent success, never healed
 *      by overwriting committed stamps (the shared
 *      RefundRecoveryVerdict rule).
 *
 * anchorUnresolved() is the sibling entry for the UNRESOLVED provider
 * posture (WP-2): an unknown provider status is NOT a verdict — the
 * reservation stays OPEN with the provider movement id anchored (never
 * a terminal guess) and a dedicated audit row, so the recovery lane can
 * later GET the exact resource.
 *
 * P1-FIN-RR-01 (financial P1 remediation — lease fencing): the sibling
 * entry carries the SAME fencing invariant as finalize(): a retry
 * worker's leaseToken is verified against the LOCKED row's stored token
 * BEFORE any write (movement anchor, audit, lease release) — a stale
 * worker whose lease expired and was reclaimed by a newer token is
 * refused with the typed RetryClaimStale and mutates NOTHING. A
 * movement-conflict guard (P1-FIN-RR-01 §C) also refuses a DIFFERENT
 * provider movement id than the row already carries — the recorded
 * movement identity is never silently replaced, never left ambiguous;
 * the conflict routes to manual review through the caller's typed
 * mismatch handling. Webhook/manual callers pass no leaseToken and skip
 * the token fence entirely (an empty token is never a fencing
 * substitute).
 *
 * Provider I/O NEVER happens inside this boundary (callers pass
 * verified answers in).
 *
 * @covers PAY-007 P1-RF-02
 */
final class FinalizeRefundOperation
{
    public function __construct(
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly PaymentWebhookEventRepositoryInterface $webhookEvents,
        private readonly RefundRepositoryInterface $refunds,
        private readonly RefundRecoveryCaseRepositoryInterface $recoveryCases,
        private readonly OrderStatusMutationInterface $orderStatus,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Converge an OPEN reservation onto a verified provider answer (or
     * answer the committed no-op when it is already closed).
     *
     * @throws RefundCorrelationMismatch the movement does not exactly match the persisted operation
     * @throws RetryClaimStale           the row is open but owned by a newer claim
     */
    public function finalize(FinalizeRefund $command): RefundView
    {
        return AtomicTransaction::run(
            'refunds#' . $command->refundRef,
            function () use ($command): RefundView {
                // (1) F-04: the payment-transaction anchor FIRST.
                $transaction = $this->transactions->lockForUpdate($command->paymentTransactionId);

                if ($transaction === null) {
                    throw new \RuntimeException(sprintf(
                        'payment_transactions#%d vanished between lookup and refund finalization.',
                        $command->paymentTransactionId,
                    ));
                }

                // (2) Webhook-row serialization (PAY-006) when a webhook
                // drives the convergence: a parallel delivery that already
                // dispositioned it lands as the duplicate no-op below.
                if ($command->webhookEventId !== null) {
                    $lockedEvent = $this->webhookEvents->lockForUpdate($command->webhookEventId);

                    if ($lockedEvent !== null && $lockedEvent->processedAt !== null) {
                        return $this->committedViewFor($this->refunds->lockByReference($command->refundRef), $command);
                    }
                }

                // (3) The reservation row — canonical re-read under lock.
                $refund = $this->refunds->lockByReference($command->refundRef);

                if ($refund === null) {
                    throw new \RuntimeException(sprintf(
                        'refund "%s" vanished between lookup and finalization.',
                        $command->refundRef,
                    ));
                }

                // (4) Idempotent no-op FIRST: a terminal row answers the
                // committed view — a converging webhook or racing retry
                // never re-runs order mutation, outbox, or audit.
                if ($refund->statusValue() !== RefundStatus::REQUESTED->value
                    && $refund->statusValue() !== RefundStatus::APPROVED->value
                ) {
                    $this->assertTerminalVerdictAgreement($refund, $command);

                    if ($command->webhookEventId !== null) {
                        $this->webhookEvents->markProcessed($command->webhookEventId, $this->clock->nowString());
                    }

                    log_message(
                        'info',
                        '[payment] refund {ref} already closed as "{status}" ({origin} finalization is a no-op).',
                        ['ref' => $refund->refundRef, 'status' => $refund->statusValue(), 'origin' => $command->origin],
                    );

                    return $this->committedViewFor($refund, $command);
                }

                // (5) EXACT identity agreement — every disagreement is a
                // typed refusal, never a mutation, never an amount-only
                // acceptance.
                $reason = null;

                if ((int) $refund->paymentTransactionId !== (int) $transaction->id) {
                    $reason = 'transaction-mismatch';
                } elseif ($refund->provider !== $transaction->provider) {
                    $reason = 'provider-mismatch';
                } elseif ($command->providerCaptureId !== null
                    && $command->providerCaptureId !== $transaction->providerTxnId
                ) {
                    $reason = 'capture-mismatch';
                } elseif ($refund->providerRefundId !== null && $refund->providerRefundId !== $command->providerRefundId) {
                    $reason = 'movement-conflict';
                } elseif ($command->expectedCustomId !== null && $command->expectedCustomId !== $refund->refundRef) {
                    // P1-FIN-RR-04 §C: the provider resource's custom_id
                    // correlation MUST equal the row's OWN refundRef — a
                    // foreign or assumed correlation never reaches the
                    // terminal writes from inside this boundary.
                    $reason = 'custom-id-mismatch';
                } elseif ($command->expectedAmountMinor !== null && (int) $refund->amountMinor !== $command->expectedAmountMinor) {
                    $reason = 'amount-mismatch';
                } elseif ($command->expectedCurrency !== null && $refund->currency !== $command->expectedCurrency) {
                    $reason = 'currency-mismatch';
                } elseif ($transaction->statusValue() !== 'verified') {
                    $reason = 'transaction-not-verified';
                }

                if ($reason !== null) {
                    throw RefundCorrelationMismatch::forReason($reason, $refund->refundRef);
                }

                // (6) Retry fencing (invariant 13 + P1-FIN-RR-05): the row
                // is OPEN — only the CURRENT claim owner may converge it.
                // STRICT equality including NULL semantics: a NULL stored
                // token means NO retry worker currently owns the lease — it
                // is never a wildcard an old non-null token satisfies; any
                // non-null command token that differs from the stored
                // token (including a stored NULL) is stale and refused.
                if ($command->leaseToken !== null
                    && $refund->retryLeaseToken !== $command->leaseToken
                ) {
                    throw RetryClaimStale::forToken($refund->refundRef, $command->leaseToken, $refund->retryLeaseToken);
                }

                // (7) The guarded transition (requested|approved ->
                // processed|approved|rejected only).
                TransitionGuard::assert(
                    $refund->statusValue(),
                    $command->to->value,
                    RefundStatus::MAP,
                    'refunds#' . (string) $refund->id,
                );

                $processedAt = $command->to === RefundStatus::PROCESSED ? $this->clock->nowString() : null;

                // An EMPTY movement id (a manual resolution of a never-recorded
                // movement) must never overwrite the column with '' — null wins.
                $this->refunds->updateStatus(
                    (int) $refund->id,
                    $command->to,
                    $command->providerRefundId !== '' ? $command->providerRefundId : null,
                    $processedAt,
                );

                // (8) Order mutation exactly once — judged against the
                // LOCKED transaction's captured amount; an order already
                // raced into a refund state logs and skips (the refund row
                // stands).
                $orderId = (int) $transaction->orderId;

                if ($command->to === RefundStatus::PROCESSED) {
                    try {
                        if ($refund->amountMinor >= (int) $transaction->amountMinor) {
                            $this->orderStatus->markRefundFull($orderId, 'refund processed via provider');
                        } else {
                            $this->orderStatus->markRefundPartial($orderId, 'refund processed via provider');
                        }
                    } catch (InvalidTransitionException $exception) {
                        log_message(
                            'info',
                            '[payment] order #{id} already in a refund state ({msg}); refund row stands.',
                            ['id' => $orderId, 'msg' => $exception->getMessage()],
                        );
                    }
                }

                // (9) ONE outbox event (Finance receives the operation's
                // OWN refund_ref — the ADR-0032 per-operation ledger
                // identity) + ONE audit row.
                if ($command->to === RefundStatus::PROCESSED) {
                    $this->outbox->append(new RefundProcessed(
                        $refund->refundRef,
                        $orderId,
                        $refund->amountMinor,
                        $refund->currency,
                        $this->clock->now(),
                    ));

                    $auditAction = 'finance.refund_processed';
                } elseif ($command->to === RefundStatus::APPROVED) {
                    $this->outbox->append(new RefundApproved(
                        $refund->refundRef,
                        $orderId,
                        $refund->amountMinor,
                        $refund->currency,
                        $this->clock->now(),
                    ));

                    $auditAction = 'finance.refund_approved';
                } else {
                    $auditAction = 'finance.refund_rejected';
                }

                $this->audit->record(
                    $auditAction,
                    'refund',
                    (int) $refund->id,
                    [
                        'order_id'           => $orderId,
                        'refund_ref'         => $refund->refundRef,
                        'provider_refund_id' => $command->providerRefundId,
                        'amount_minor'       => $refund->amountMinor,
                        'currency'           => $refund->currency,
                        'origin'             => $command->origin,
                    ],
                );

                // (10) The lease releases with the committed outcome —
                // exactly once, in this boundary (a stale worker finds the
                // row terminal at (4) and never reaches here).
                $this->refunds->updateRetryMetadata(
                    (int) $refund->id,
                    $refund->firstProviderRequestAt,
                    $refund->retryAttempts,
                    $refund->lastAttemptAt,
                    null,
                    null,
                );

                // (10b) P1-FIN-RR-03 — the case lifecycle converges with the
                // refund: a TERMINAL transition resolves the operation's
                // OPEN recovery case in THIS commit (processed→processed,
                // rejected→rejected; approved is non-terminal — the case
                // stays open). The conditional resolve-if-open keeps the
                // first committed decision and its stamps.
                if ($command->to === RefundStatus::PROCESSED || $command->to === RefundStatus::REJECTED) {
                    $resolution = $command->to === RefundStatus::PROCESSED
                        ? RefundRecoveryCase::RESOLUTION_PROCESSED
                        : RefundRecoveryCase::RESOLUTION_REJECTED;

                    $this->resolveOpenCaseFor($refund, $resolution, 'auto:' . $command->origin, null);
                }

                if ($command->webhookEventId !== null) {
                    $this->webhookEvents->markProcessed($command->webhookEventId, $this->clock->nowString());
                }

                return new RefundView(
                    refundId: (int) $refund->id,
                    refundRef: $refund->refundRef,
                    orderId: $orderId,
                    amountMinor: $refund->amountMinor,
                    currency: $refund->currency,
                    status: $command->to->value,
                    processedAt: $processedAt,
                );
            },
        );
    }

    /**
     * The UNRESOLVED posture (WP-2): an unknown provider status keeps
     * the reservation OPEN (over-reservation is safe; an unjustified
     * release is not) while anchoring the movement id the answer carried
     * — the recovery lane can later GET the exact resource and converge
     * it without a second POST. No order mutation, no outbox event (the
     * finance events are terminal-state effects), one audit row, and the
     * lease releases (the attempt is over; its outcome is recorded).
     *
     * @throws RefundCorrelationMismatch the movement contradicts the row's recorded identity
     * @throws RetryClaimStale           the row is open but owned by a newer claim
     */
    public function anchorUnresolved(FinalizeRefund $command): RefundView
    {
        return AtomicTransaction::run(
            'refunds#' . $command->refundRef,
            function () use ($command): RefundView {
                $transaction = $this->transactions->lockForUpdate($command->paymentTransactionId);

                if ($transaction === null) {
                    throw new \RuntimeException(sprintf(
                        'payment_transactions#%d vanished between lookup and the unresolved anchor.',
                        $command->paymentTransactionId,
                    ));
                }

                $refund = $this->refunds->lockByReference($command->refundRef);

                if ($refund === null) {
                    throw new \RuntimeException(sprintf(
                        'refund "%s" vanished between lookup and the unresolved anchor.',
                        $command->refundRef,
                    ));
                }

                // A CONVERGING webhook may have closed the row while the
                // provider call was in flight — the canonical row decides.
                if ($refund->statusValue() !== RefundStatus::REQUESTED->value
                    && $refund->statusValue() !== RefundStatus::APPROVED->value
                ) {
                    if ($command->webhookEventId !== null) {
                        $this->webhookEvents->markProcessed($command->webhookEventId, $this->clock->nowString());
                    }

                    return $this->committedViewFor($refund, $command);
                }

                // (5a) Movement-conflict guard (P1-FIN-RR-01 §C): the row
                // already carries a RECORDED movement id — a DIFFERENT
                // non-empty command movement is an identity conflict, never
                // a silent overwrite/skip: stop, route to manual review
                // through the typed mismatch.
                if ($command->providerRefundId !== ''
                    && $refund->providerRefundId !== null
                    && $refund->providerRefundId !== $command->providerRefundId
                ) {
                    throw RefundCorrelationMismatch::forReason('movement-conflict', $refund->refundRef);
                }

                // (5b) Retry fencing (P1-FIN-RR-01 §B + P1-FIN-RR-05): the
                // row is OPEN — a retry worker may anchor ONLY while its
                // token is still the stored claim (a null stored token
                // means no active claim this stale worker ever owned —
                // refuse as well, NULL is not ownership; a webhook or
                // manual caller carries NO token and never fences).
                // Verified BEFORE any movement anchor, audit row, or lease
                // release is written: a stale worker mutates nothing.
                if ($command->leaseToken !== null
                    && $refund->retryLeaseToken !== $command->leaseToken
                ) {
                    throw RetryClaimStale::forToken($refund->refundRef, $command->leaseToken, $refund->retryLeaseToken);
                }

                if ($command->providerRefundId !== '' && $refund->providerRefundId === null) {
                    $this->refunds->recordProviderRefundId((int) $refund->id, $command->providerRefundId);
                }

                $this->audit->record(
                    'payment.refund_unresolved',
                    'refund',
                    (int) $refund->id,
                    [
                        'order_id'           => (int) $refund->orderId,
                        'refund_ref'         => $refund->refundRef,
                        'provider_refund_id' => $command->providerRefundId !== '' ? $command->providerRefundId : null,
                        'amount_minor'       => $refund->amountMinor,
                        'currency'           => $refund->currency,
                        'origin'             => $command->origin,
                        'reason'             => 'provider answered an unknown refund status; reservation held open',
                    ],
                );

                // The lease releases: the attempt concluded with a recorded
                // (non-terminal) outcome; the retry lane may claim again.
                $this->refunds->updateRetryMetadata(
                    (int) $refund->id,
                    $refund->firstProviderRequestAt,
                    $refund->retryAttempts,
                    $refund->lastAttemptAt,
                    null,
                    null,
                );

                if ($command->webhookEventId !== null) {
                    $this->webhookEvents->markProcessed($command->webhookEventId, $this->clock->nowString());
                }

                return new RefundView(
                    refundId: (int) $refund->id,
                    refundRef: $refund->refundRef,
                    orderId: (int) $refund->orderId,
                    amountMinor: $refund->amountMinor,
                    currency: $refund->currency,
                    status: $refund->statusValue(),
                    processedAt: null,
                );
            },
        );
    }

    /** The committed view of a (already) terminal row. */
    private function committedViewFor(?Refund $refund, FinalizeRefund $command): RefundView
    {
        if ($refund === null) {
            throw new \RuntimeException(sprintf(
                'refund "%s" vanished before the committed view could be answered.',
                $command->refundRef,
            ));
        }

        return new RefundView(
            refundId: (int) $refund->id,
            refundRef: $refund->refundRef,
            orderId: (int) $refund->orderId,
            amountMinor: $refund->amountMinor,
            currency: $refund->currency,
            status: $refund->statusValue(),
            processedAt: $refund->processedAt,
        );
    }

    // ------------------------------------------------------------------
    // P1-FIN-RR-03 — the recovery-case lifecycle convergence
    // ------------------------------------------------------------------

    /**
     * A CONTRADICTING verdict against a committed terminal row is a
     * typed refusal (never a silent overwrite of the committed state,
     * never a hidden inconsistency): processed vs rejected only — an
     * 'approved' convergence onto a terminal row is a lineage
     * predecessor, not a contradiction, and stays the committed no-op.
     * A MATCHING verdict heals any legacy OPEN case idempotently (rows
     * that went terminal before this convergence existed).
     *
     * P1-FIN-RR-06: a RESOLVED case whose persisted verdict DISAGREES
     * with the refund's committed terminal status is a typed integrity
     * conflict — the refund row and its case represent the SAME
     * operation and may never carry conflicting terminal verdicts. The
     * conflict is surfaced for reconciliation; no committed stamp is
     * overwritten and the no-op never answers a successful committed
     * view over an inconsistent pair.
     */
    private function assertTerminalVerdictAgreement(Refund $refund, FinalizeRefund $command): void
    {
        $terminal = $refund->statusValue();
        $verdict  = $command->to->value;

        $contradicts = ($terminal === RefundStatus::PROCESSED->value && $verdict === RefundStatus::REJECTED->value)
            || ($terminal === RefundStatus::REJECTED->value && $verdict === RefundStatus::PROCESSED->value);

        if ($contradicts) {
            throw RefundCorrelationMismatch::forReason('terminal-verdict-conflict', $refund->refundRef);
        }

        $case = $this->recoveryCases->findForRefund((int) $refund->id);

        // The shared consistency rule (P1-FIN-RR-06): a resolved case
        // must AGREE with the committed terminal refund status.
        RefundRecoveryVerdict::assertCaseAgreesWithTerminalRefund($refund, $case);

        // The matching no-op: heal a legacy OPEN case with the COMMITTED
        // verdict (the row's own terminal status — the authoritative
        // answer, regardless of the converging lane's origin).
        if ($case !== null && $case->isOpen()) {
            $resolution = $terminal === RefundStatus::PROCESSED->value
                ? RefundRecoveryCase::RESOLUTION_PROCESSED
                : RefundRecoveryCase::RESOLUTION_REJECTED;

            $this->resolveOpenCaseFor($refund, $resolution, 'auto:' . $command->origin . ' (legacy heal)', null);
        }
    }

    /**
     * Resolve the operation's OPEN case with the committed verdict — the
     * conditional compare-and-set: only the FIRST committed decision
     * wins; a same-decision replay is a no-op; a committed decision's
     * actor/evidence stamps are never overwritten. One honest audit row
     * fires only when this boundary is the one that resolved the case.
     *
     * P1-FIN-RR-06: a case that is ALREADY resolved must AGREE with the
     * verdict this boundary is committing — a disagreeing persisted
     * resolution is the typed integrity conflict (never healed, never
     * overwritten); an agreeing one is the idempotent no-op.
     */
    private function resolveOpenCaseFor(Refund $refund, string $resolution, string $evidenceRef, ?int $actorId): void
    {
        $case = $this->recoveryCases->findForRefund((int) $refund->id);

        if ($case === null) {
            return;
        }

        if (! $case->isOpen()) {
            // The already-resolved case must agree with the verdict being
            // committed (P1-FIN-RR-06): a refund going processed while its
            // case stands resolved/rejected (or the inverse) is an
            // inconsistent pair — refuse the transition rather than
            // silently diverging or overwriting the committed stamps.
            if ($case->resolution !== $resolution) {
                throw RefundCorrelationMismatch::forReason('recovery-case-verdict-conflict', $refund->refundRef);
            }

            return;
        }

        $outcome = $this->recoveryCases->resolveIfOpen(
            (int) $case->id,
            $resolution,
            $actorId,
            $evidenceRef,
            $this->clock->nowString(),
        );

        if ($outcome === 'resolved') {
            $this->audit->record(
                'payment.refund_recovery_resolved',
                'refund',
                (int) $refund->id,
                [
                    'refund_ref'   => $refund->refundRef,
                    'resolution'   => $resolution,
                    'evidence_ref'  => $evidenceRef,
                    'origin'       => 'finalizer',
                ],
            );
        }
    }
}
