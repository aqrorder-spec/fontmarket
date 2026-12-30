<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Authorization\ActorContextFactory;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Identity\OpaqueId;
use Common\Persistence\UniqueKeyViolation;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Application\DTO\RefundView;
use Modules\Payment\Application\DTO\RetryRefundOutcome;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed;
use Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch;
use Modules\Payment\Domain\Exceptions\RetryClaimStale;
use Modules\Payment\Domain\Services\RefundCaptureIdentityPolicy;
use Modules\Payment\Domain\Services\RefundRetryPolicy;

/**
 * Retry the SAME existing refund operation (P1-RF-02 follow-up — retry &
 * recovery; WP-1; ADR-0034): a timeout, worker crash, or lost provider
 * response NEVER forces a new refundRef — the retry reuses the persisted
 * reservation, the exact provider capture, amount, currency, custom_id,
 * and the deterministic PayPal-Request-Id ("refund-" + refundRef).
 *
 * The state-decision table (spec §3.2) drives everything:
 *
 *   requested + movement KNOWN   -> GET the exact provider resource
 *                                  OUTSIDE any DB transaction, verify its
 *                                  identity, converge through the shared
 *                                  finalizer. NEVER a POST.
 *   requested + movement UNKNOWN
 *     window safely OPEN         -> replay the exact POST with the SAME
 *                                  operation key (provider idempotency).
 *     window EXPIRED / undocumented -> NO POST: a durable manual-review
 *                                  case (refund_recovery_cases), the
 *                                  reservation keeps holding its cap.
 *   approved  + movement KNOWN   -> GET/reconcile (lookup only).
 *   approved  + movement UNKNOWN -> hold for reconciliation evidence
 *                                  (manual case), never an assumed POST.
 *   processed | rejected         -> terminal no-op, ZERO provider I/O.
 *
 * Lease/fencing (invariant 13): the claim (opaque token + bounded expiry,
 * LEASE_TTL_MINUTES) is committed in a SHORT AtomicTransaction BEFORE
 * any provider I/O — F-04 anchor order: payment-transaction row FIRST,
 * then the refund row by exact reference. A second worker meeting a LIVE
 * lease returns typed already-in-progress with NO provider call. A lease
 * survives process death and is reclaimable after expiry with a FRESH
 * token; a stale worker's finalization is refused by the finalizer's
 * fencing check (a terminal row answers the committed no-op first —
 * idempotence beats fencing, spec WP-1 #9).
 *
 * P1-FIN-RR-01 (financial P1 remediation — lease fencing): every lease
 * RELEASE is now a compare-and-set carrying the calling worker's OWN
 * token (releaseLeaseIfOwned): the conditional UPDATE matches the stored
 * token, so a stale worker (expired lease, reclaimed by a newer token)
 * can never delete the newer worker's lease or stomp its attempt
 * metadata — a zero-affected-row CAS is a stale claim the caller
 * deliberately ignores (the newer owner's state stands). The sibling
 * anchorUnresolved() path carries the SAME fencing refusal as
 * finalize() (typed RetryClaimStale) plus a movement-conflict guard.
 *
 * Provider I/O is ALWAYS outside database transactions; the ambiguous
 * failure posture keeps the reservation OPEN (never 'rejected' on a
 * timeout) and releases the lease so a later retry can claim it.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RetryRefundOperation
{
    /** Bounded single-worker retry lease TTL (minutes). */
    public const LEASE_TTL_MINUTES = 15;

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly RefundRepositoryInterface $refunds,
        private readonly FinalizeRefundOperation $finalizer,
        private readonly RefundRecoveryCaseRepositoryInterface $recoveryCases,
        private readonly RefundRetryPolicy $policy,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * PM6-REM-01 (PM-AUD-06 PM6-PAY-02, 2026-12-30): the INTERACTIVE retry
     * surface gains a gated operator — `--by <operatorUserId>` resolves
     * against the real RBAC directory and must hold
     * finance.refunds.process (the 'finance' group / the admin wildcard);
     * an unknown or unprivileged operator is refused fail-closed with an
     * AUDITED refusal row and zero movement. The DEFAULT operator id 0 is
     * the explicit SYSTEM arm — the scheduled/internal recovery lanes
     * (ProcessRefund, ReconcileRefunds, the settle_child workers) where
     * no operator exists: the gate never applies there.
     *
     * @throws \RuntimeException an operator id that resolves to no
     *                            authorized principal (the audited refusal)
     * @throws \Modules\Payment\Domain\Exceptions\GatewayUnavailable surfaced transport failure (reservation stays OPEN)
     */
    public function handle(string $refundRef, int $operatorId = 0): RetryRefundOutcome
    {
        if ($operatorId !== 0) {
            $operator = ActorContextFactory::forUserId($operatorId);

            if ($operator === null || ! Authorizer::forActor($operator)->can(Permissions::FINANCE_REFUNDS_PROCESS)) {
                log_message(
                    'error',
                    '[payment] refund retry REFUSED for "{ref}": operator #{id} is not an authorized principal (finance.refunds.process required).',
                    ['ref' => $refundRef, 'id' => $operatorId],
                );

                $this->audit->record(
                    'payment.retry_refund_refused_unauthorized',
                    'user',
                    $operatorId,
                    [
                        'refund_ref'          => $refundRef,
                        'operator_id'         => $operatorId,
                        'required_permission' => Permissions::FINANCE_REFUNDS_PROCESS,
                        'correlation'         => 'payment.refund_retry',
                    ],
                );

                throw new \RuntimeException(sprintf(
                    'Operator #%d is not an authorized principal for refund retry (finance.refunds.process required — the finance group or the admin wildcard).',
                    $operatorId,
                ));
            }
        }

        $refundRef = trim($refundRef);

        if ($refundRef === '') {
            return RetryRefundOutcome::refused('empty-reference');
        }

        // (1) Advisory read (the claim boundary re-reads canonically).
        $advisory = $this->refunds->findByReference($refundRef);

        if ($advisory === null) {
            return RetryRefundOutcome::refused('unknown-reference');
        }

        if ($this->isTerminal($advisory->statusValue())) {
            // Terminal no-op: never a provider call for a closed
            // operation (a genuinely NEW refund is a separately
            // authorized business operation through ProcessRefund).
            return RetryRefundOutcome::alreadyClosed($this->viewOf($advisory));
        }

        // (2) Claim the lease + canonical revalidation inside ONE short
        // boundary, F-04 anchor order: payment transaction row FIRST.
        $claim = $this->claim($refundRef);

        if ($claim->outcome !== 'claimed') {
            return match ($claim->outcome) {
                'unknown-reference'  => RetryRefundOutcome::refused('unknown-reference'),
                'already-closed'    => RetryRefundOutcome::alreadyClosed($claim->view),
                'already-in-progress' => RetryRefundOutcome::alreadyInProgress($claim->reason ?? ''),
                'missing-transaction' => RetryRefundOutcome::refused('missing-transaction'),
                'provider-mismatch'  => RetryRefundOutcome::refused('provider-mismatch'),
                'transaction-not-verified' => RetryRefundOutcome::refused('transaction-not-verified'),
                default             => RetryRefundOutcome::refused($claim->outcome),
            };
        }

        /** @var Refund $row the canonically locked reservation (lease claimed). */
        $row       = $claim->row;
        $txn       = $claim->transaction;
        $leaseToken = $claim->leaseToken;

        // (3) Provider I/O OUTSIDE any database transaction — the §3.2
        // decision table on the CANONICAL row.
        try {
            if ($row->providerRefundId !== null) {
                return $this->recoverKnownMovement($row, (int) $txn->id, $leaseToken);
            }

            if ($row->statusValue() === RefundStatus::APPROVED->value) {
                // approved + movement unknown: hold for reconciliation
                // evidence — never an assumed POST, never a new row.
                $this->releaseLease((int) $row->id, $leaseToken);

                return $this->openManualReviewCase(
                    $row,
                    (int) $txn->id,
                    (string) $txn->providerTxnId,
                    RefundRecoveryCase::REASON_MANUAL_HOLD,
                    'approved without a recorded movement id — inspect audit/provider evidence before any disposition',
                );
            }

            // requested + movement unknown: replay only while the
            // provider's idempotency-key retention window is SAFELY open.
            $firstRequestAt = $row->firstProviderRequestAt ?? $row->createdAt;

            if (! $this->policy->replayWindowIsOpen(
                $firstRequestAt !== null ? new \DateTimeImmutable($firstRequestAt) : null,
                new \DateTimeImmutable($this->clock->nowString()),
            )) {
                $this->releaseLease((int) $row->id, $leaseToken);

                return $this->openManualReviewCase(
                    $row,
                    (int) $txn->id,
                    (string) $txn->providerTxnId,
                    RefundRecoveryCase::REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT,
                    'the provider idempotency window is expired (or undocumented for this provider) and the movement id is unknown — no automatic POST is possible',
                );
            }

            // (4) The EXACT replay: same refundRef, same derived key, same
            // capture, amount, currency, and persisted reason — the
            // request is semantically identical to the original operation.
            $result = $this->gateway->refund(new RefundGatewayRequest(
                providerTxnId: (string) $txn->providerTxnId,
                amountMinor: $row->amountMinor,
                currency: $row->currency,
                reason: $row->reason ?? 'refund',
                refundRef: $row->refundRef,
                providerRequestId: RefundGatewayRequest::deriveProviderRequestId($row->refundRef),
            ));

            // (5) The single canonical finalization path (WP-4) — with
            // OUR lease token for fencing.
            if ($result->status === 'unresolved') {
                $view = $this->finalizer->anchorUnresolved(new FinalizeRefund(
                    refundRef: $row->refundRef,
                    paymentTransactionId: (int) $txn->id,
                    providerRefundId: $result->refundId,
                    to: RefundStatus::REQUESTED,
                    leaseToken: $leaseToken,
                    origin: 'retry',
                ));

                return RetryRefundOutcome::unresolved($view);
            }

            $to = match ($result->status) {
                'processed' => RefundStatus::PROCESSED,
                'approved'  => RefundStatus::APPROVED,
                default     => RefundStatus::REJECTED,
            };

            $view = $this->finalizer->finalize(new FinalizeRefund(
                refundRef: $row->refundRef,
                paymentTransactionId: (int) $txn->id,
                providerRefundId: $result->refundId,
                to: $to,
                leaseToken: $leaseToken,
                origin: 'retry',
            ));

            return RetryRefundOutcome::retried($view);
        } catch (GatewayUnavailable $unavailable) {
            // Ambiguous transport outcome: the reservation stays OPEN
            // (never 'rejected' on a timeout); the lease releases so a
            // later retry can claim the operation again.
            $this->releaseLease((int) $row->id, $leaseToken);

            throw $unavailable;
        } catch (RetryClaimStale $stale) {
            // A webhook or a NEWER worker converged/reclaimed the
            // operation while our provider I/O was in flight: re-read the
            // canonical row and answer ITS committed state (no repeated
            // effects; OUR lease was never the owner after the reclaim —
            // the CAS release below would refuse it anyway).
            $canonical = $this->refunds->findByReference($refundRef);

            if ($canonical !== null && $this->isTerminal($canonical->statusValue())) {
                return RetryRefundOutcome::alreadyClosed($this->viewOf($canonical));
            }

            // P1-FIN-RR-05: the row is still open but carries NO current
            // lease token — ownership was LOST (a later worker claimed and
            // legitimately released its own lease). The honest answer for
            // this stale worker is the refused stale-claim result: it may
            // not finalize, and it NEVER claims a newer live owner exists
            // (none is verified). A FRESH claim (a new retry) converges
            // the operation under its own token.
            if ($canonical !== null && $canonical->retryLeaseToken === null) {
                return RetryRefundOutcome::refused(
                    'stale-claim-ownership-lost (no current lease owner — the stale worker may not finalize; re-claim the lease to converge the operation)',
                );
            }

            // Still open and owned by a NEWER claim — the honest answer
            // for this stale worker is typed already-in-progress with the
            // live lease expiry, never a false 'already-closed' view of an
            // open row, and NEVER a mutation of the newer worker's state.
            return RetryRefundOutcome::alreadyInProgress(
                $canonical !== null && $canonical->retryLeaseExpiresAt !== null
                    ? 'the operation is owned by a newer retry claim (live until ' . $canonical->retryLeaseExpiresAt . ')'
                    : 'the operation is owned by a newer retry claim',
            );
        } catch (RefundCorrelationMismatch $mismatch) {
            // The provider's answer disagrees with the reservation:
            // nothing converged; a visible manual case owns the
            // resolution. The lease releases.
            $this->releaseLease((int) $row->id, $leaseToken);

            return $this->openManualReviewCase(
                $row,
                (int) $txn->id,
                (string) $txn->providerTxnId,
                RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY,
                $mismatch->getMessage(),
            );
        }
    }

    // ------------------------------------------------------------------
    // Known movement: GET-only recovery (never a POST)
    // ------------------------------------------------------------------

    private function recoverKnownMovement(Refund $row, int $transactionId, string $leaseToken): RetryRefundOutcome
    {
        $resource = $this->gateway->refundResource((string) $row->providerRefundId);

        if ($resource === null) {
            // 404 is NOT proof no refund happened: keep the reservation
            // non-terminal, hold the movement anchor, route to manual.
            $this->releaseLease((int) $row->id, $leaseToken);

            return $this->openManualReviewCase(
                $row,
                $transactionId,
                null,
                RefundRecoveryCase::REASON_LOOKUP_UNAVAILABLE,
                'the provider reports no such refund movement for the recorded movement id',
            );
        }

        // P1-FIN-RR-04 — STRICT provider resource identity, verified
        // BEFORE any finalization write. The resource's ACTUAL movement id
        // (parsed from the provider's RESPONSE, never the request echo)
        // must equal the row's recorded movement; the provider's custom_id
        // correlation must equal the operation's OWN refundRef EXACTLY —
        // never null, never a foreign reference, never an amount-only or
        // capture-only fallback. Any disagreement: no terminal state, no
        // ledger movement, no movement marked verified — a durable manual
        // case with safe diagnostics owns the resolution.
        if ($resource->refundId !== (string) $row->providerRefundId) {
            $this->releaseLease((int) $row->id, $leaseToken);

            return $this->openManualReviewCase(
                $row,
                $transactionId,
                $resource->captureId,
                RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY,
                sprintf(
                    'the provider resource answered movement id "%s" while the reservation recorded "%s" — the resource identity is not this operation\'s movement',
                    $resource->refundId,
                    (string) $row->providerRefundId,
                ),
            );
        }

        if ($resource->customId === null || $resource->customId !== $row->refundRef) {
            $this->releaseLease((int) $row->id, $leaseToken);

            return $this->openManualReviewCase(
                $row,
                $transactionId,
                $resource->captureId,
                RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY,
                $resource->customId === null
                    ? 'the provider resource carries no custom_id correlation for this operation'
                    : sprintf(
                        'the provider resource\'s custom_id correlation ("%s") is not this operation\'s refundRef ("%s")',
                        $resource->customId,
                        $row->refundRef,
                    ),
            );
        }

        if ($resource->status === 'unresolved') {
            // Unknown provider vocabulary: never a terminal guess — the
            // reservation stays open, the outcome is visible.
            $this->releaseLease((int) $row->id, $leaseToken);

            return $this->openManualReviewCase(
                $row,
                $transactionId,
                $resource->captureId,
                RefundRecoveryCase::REASON_PROVIDER_STATUS_UNRESOLVED,
                'the provider resource carries an unknown refund status (' . $resource->rawStatus . ')',
            );
        }

        // P2-RR-09: the provider-specific recovery contract — PayPal's
        // refund resource proves its ORIGINAL capture ONLY through the
        // documented up link (the resource field list carries no
        // alternate authoritative capture identity; see
        // RefundCaptureIdentityPolicy for the citations). When the
        // provider REQUIRES that relationship and this resource cannot
        // carry it (missing, blank, malformed, or foreign up link), the
        // recovery CANNOT verify the original-capture identity: durable
        // manual review BEFORE any finalization — no terminal refund
        // status, no order mutation, no finance.refund_processed outbox
        // event, no Finance ledger booking may follow from a resource
        // that never proved which capture it refunds. The policy stays
        // provider-specific (never imposed on providers whose contracts
        // express the capture identity differently — constraint #9).
        if (RefundCaptureIdentityPolicy::forProvider($row->provider)->recoveryRequiresCaptureIdentity()
            && ($resource->captureId === null || $resource->captureId === '')
        ) {
            $this->releaseLease((int) $row->id, $leaseToken);

            return $this->openManualReviewCase(
                $row,
                $transactionId,
                null,
                RefundRecoveryCase::REASON_CAPTURE_IDENTITY_MISSING,
                'the provider resource carries no authoritative original-capture identity (missing, blank, or malformed up link) — the original-capture relationship this provider\'s refund-recovery contract requires cannot be proven',
            );
        }

        $to = match ($resource->status) {
            'processed' => RefundStatus::PROCESSED,
            'approved'  => RefundStatus::APPROVED,
            default     => RefundStatus::REJECTED,
        };

        // Full identity verification rides INSIDE the finalizer (custom
        // id, capture, amount, currency vs the locked row + transaction).
        $view = $this->finalizer->finalize(new FinalizeRefund(
            refundRef: $row->refundRef,
            paymentTransactionId: $transactionId,
            providerRefundId: $resource->refundId,
            to: $to,
            expectedAmountMinor: $resource->amountMinor,
            expectedCurrency: $resource->currency,
            expectedCustomId: $resource->customId,
            providerCaptureId: $resource->captureId,
            leaseToken: $leaseToken,
            origin: 'recovery',
        ));

        return RetryRefundOutcome::recovered($view);
    }

    // ------------------------------------------------------------------
    // Lease claim / release
    // ------------------------------------------------------------------

    /**
     * The bounded single-worker claim: ONE short AtomicTransaction with
     * the F-04 anchor order (payment-transaction row FIRST, then the
     * refund row by exact reference), the full canonical revalidation,
     * and the lease commit — BEFORE any provider I/O.
     */
    private function claim(string $refundRef): object
    {
        return AtomicTransaction::run(
            'refunds#' . $refundRef,
            function () use ($refundRef): object {
                $advisory = $this->refunds->findByReference($refundRef);

                if ($advisory === null) {
                    return $this->unclaimed('unknown-reference');
                }

                $transaction = $this->transactions->lockForUpdate((int) $advisory->paymentTransactionId);

                if ($transaction === null) {
                    return $this->unclaimed('missing-transaction');
                }

                $row = $this->refunds->lockByReference($refundRef);

                if ($row === null) {
                    return $this->unclaimed('unknown-reference');
                }

                // Canonical revalidation from the LOCKED row.
                if ($this->isTerminal($row->statusValue())) {
                    return $this->unclaimed('already-closed', null, null, $row);
                }

                if ($row->provider !== $transaction->provider) {
                    return $this->unclaimed('provider-mismatch');
                }

                if ($transaction->statusValue() !== 'verified') {
                    return $this->unclaimed('transaction-not-verified');
                }

                // The live-lease check (a claimant's lease expires by TTL;
                // an expired or absent lease is reclaimable with a FRESH
                // token — the fencing invariant lives in the finalizer).
                $now = $this->clock->nowString();

                if ($row->retryLeaseToken !== null
                    && $row->retryLeaseExpiresAt !== null
                    && $row->retryLeaseExpiresAt > $now
                ) {
                    return $this->unclaimed('already-in-progress', $row->retryLeaseExpiresAt);
                }

                $leaseToken    = 'LEASE-' . OpaqueId::generate();
                $leaseExpiresAt = (new \DateTimeImmutable($now))
                    ->modify(sprintf('+%d minutes', self::LEASE_TTL_MINUTES))
                    ->format('Y-m-d H:i:s');

                // first_provider_request_at is WRITE-ONCE: the row's
                // anchor or (for a legacy row without one) its created_at
                // — the earliest possible request timestamp, never "now".
                $first = $row->firstProviderRequestAt ?? $row->createdAt;

                $this->refunds->updateRetryMetadata(
                    (int) $row->id,
                    $first,
                    $row->retryAttempts + 1,
                    $now,
                    $leaseToken,
                    $leaseExpiresAt,
                );

                return (object) [
                    'outcome'      => 'claimed',
                    'row'          => $row->withRetryMetadata($first, $row->retryAttempts + 1, $now, $leaseToken, $leaseExpiresAt),
                    'transaction'  => $transaction,
                    'leaseToken'  => $leaseToken,
                ];
            },
        );
    }

    /**
     * P1-FIN-RR-01 (lease fencing): the token-carrying compare-and-set
     * release — ONE short boundary whose conditional UPDATE matches the
     * STORED token. A stale worker's token no longer matches (its lease
     * expired and was reclaimed): zero rows change, the newer worker's
     * lease and attempt metadata stand, and the stale claim is simply
     * over — never an error the operator must triage (the row is not
     * ours to mutate anymore). Only the two lease columns ever move:
     * first_provider_request_at, retry_attempts, and last_attempt_at
     * of the ACTIVE owner are never rewritten from this stale snapshot.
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

    // ------------------------------------------------------------------
    // Manual review case (the durable, operator-visible outcome)
    // ------------------------------------------------------------------

    /**
     * The durable manual-review outcome (P1-FIN-RR-02 hardened):
     *
     *  1. The case row AND its 'payment.refund_recovery_opened' audit row
     *     commit inside ONE AtomicTransaction — an insert failure leaves
     *     NO audit claiming the case was opened; an audit failure rolls
     *     the case back. Never a half-claimed success.
     *  2. The catch is NARROW: only a driver-verified duplicate-entry
     *     violation of the one-per-operation UNIQUE (refund_id) anchor may
     *     become the idempotent duplicate — a connection, begin/commit,
     *     FK, or any other failure propagates as the typed
     *     RecoveryCasePersistenceFailed (the outcome is a FAILURE, never
     *     a reported manual-review success).
     *  3. A unique conflict is still NOT proof: the existing row is
     *     re-read and its identity VERIFIED (refund id + refundRef +
     *     transaction + order) and must still be OPEN — only then the
     *     'payment.refund_recovery_duplicate_verified' audit + the
     *     manual-review outcome answer the EXISTING case.
     *
     * No provider HTTP call ever happens inside this boundary.
     */
    private function openManualReviewCase(
        Refund $row,
        int $transactionId,
        ?string $providerCaptureId,
        string $reasonCode,
        string $detail,
    ): RetryRefundOutcome {
        try {
            $caseId = AtomicTransaction::run(
                'refund_recovery_cases#' . $row->refundRef,
                function () use ($row, $transactionId, $providerCaptureId, $reasonCode, $detail): int {
                    $caseId = $this->recoveryCases->insert(RefundRecoveryCase::open(
                        refundId: (int) $row->id,
                        refundRef: $row->refundRef,
                        paymentTransactionId: $transactionId,
                        orderId: (int) $row->orderId,
                        provider: $row->provider,
                        providerCaptureId: $providerCaptureId,
                        amountMinor: $row->amountMinor,
                        currency: $row->currency,
                        reasonCode: $reasonCode,
                    ));

                    $this->audit->record(
                        'payment.refund_recovery_opened',
                        'refund',
                        (int) $row->id,
                        [
                            'refund_ref'    => $row->refundRef,
                            'reason_code'  => $reasonCode,
                            'case_id'      => $caseId,
                            'amount_minor' => $row->amountMinor,
                            'currency'     => $row->currency,
                            'detail'       => $detail,
                        ],
                    );

                    return $caseId;
                },
            );
        } catch (\Throwable $failure) {
            // (2) The narrow classification: ONLY the unique-anchor
            // duplicate may proceed to verification — every other shape
            // (connection, transaction begin/commit, FK violation, lock
            // timeout, malformed statement) is an OPERATION FAILURE.
            if (! UniqueKeyViolation::onTable($failure, 'refund_recovery_cases')) {
                $this->auditPersistenceFailure($row, $reasonCode, $failure);

                throw RecoveryCasePersistenceFailed::forFailure($row->refundRef, $failure);
            }

            // (3) The existing case must be VERIFIED as this operation's
            // own still-open case — a unique hit alone is never proof.
            $existing = $this->recoveryCases->findForRefund((int) $row->id);

            if ($existing === null
                || $existing->refundId !== (int) $row->id
                || $existing->refundRef !== $row->refundRef
                || (int) $existing->paymentTransactionId !== $transactionId
                || (int) $existing->orderId !== (int) $row->orderId
            ) {
                $this->auditPersistenceFailure(
                    $row,
                    $reasonCode,
                    $failure,
                    'unique conflict, but the existing row is not this operation\'s case',
                );

                throw RecoveryCasePersistenceFailed::forUnverifiableDuplicate(
                    $row->refundRef,
                    $existing === null
                        ? 'the conflicting row vanished on re-read'
                        : 'identity disagreement (refund id / ref / transaction / order)',
                );
            }

            if (! $existing->isOpen()) {
                $this->auditPersistenceFailure(
                    $row,
                    $reasonCode,
                    $failure,
                    'the existing case is already resolved',
                );

                throw RecoveryCasePersistenceFailed::forAlreadyResolved(
                    $row->refundRef,
                    $existing->resolution ?? 'unknown',
                    $existing->resolvedAt,
                );
            }

            // The VERIFIED idempotent duplicate: the case exists, is OPEN,
            // and belongs to exactly this operation — the outcome answers
            // the EXISTING case (never a second row), with the honest
            // 'duplicate verified' audit trail.
            $this->audit->record(
                'payment.refund_recovery_duplicate_verified',
                'refund',
                (int) $row->id,
                [
                    'refund_ref'       => $row->refundRef,
                    'reason_code'     => $reasonCode,
                    'existing_case_id' => $existing->id,
                    'detail'          => $detail,
                ],
            );

            log_message(
                'error',
                '[payment] refund {ref} routed to manual review (EXISTING case {case} verified as this operation\'s case): {detail} — the reservation still holds its cap.',
                ['ref' => $row->refundRef, 'case' => (string) ($existing->id ?? 'existing'), 'detail' => $detail],
            );

            return RetryRefundOutcome::manualReview($reasonCode);
        }

        log_message(
            'error',
            '[payment] refund {ref} routed to manual review (case {case}): {detail} — the reservation still holds its cap.',
            ['ref' => $row->refundRef, 'case' => (string) $caseId, 'detail' => $detail],
        );

        return RetryRefundOutcome::manualReview($reasonCode);
    }

    /**
     * The honest failure-side audit (P1-FIN-RR-02 §6.3): records that the
     * case PERSISTENCE FAILED — an audit row that claims nothing beyond
     * the failure itself. A failing audit write here must never mask the
     * original failure: log-and-continue.
     */
    private function auditPersistenceFailure(
        Refund $row,
        string $reasonCode,
        \Throwable $failure,
        ?string $detail = null,
    ): void {
        try {
            $this->audit->record(
                'payment.refund_recovery_persist_failed',
                'refund',
                (int) $row->id,
                [
                    'refund_ref'   => $row->refundRef,
                    'reason_code'  => $reasonCode,
                    'failure'      => $failure::class,
                    'detail'       => $detail,
                ],
            );
        } catch (\Throwable $auditFailure) {
            log_message(
                'error',
                '[payment] refund {ref} recovery-case persistence failure could not be audited ({audit}): the case is NOT confirmed open.',
                ['ref' => $row->refundRef, 'audit' => $auditFailure->getMessage()],
            );
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function isTerminal(string $status): bool
    {
        return ! in_array($status, [RefundStatus::REQUESTED->value, RefundStatus::APPROVED->value], true);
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

    /** @internal claim-closure marker */
    private function unclaimed(string $outcome, ?string $reason = null, ?RefundView $view = null, ?Refund $row = null): object
    {
        if ($view === null && $row !== null) {
            $view = $this->viewOf($row);
        }

        return (object) [
            'outcome' => $outcome,
            'reason'  => $reason,
            'view'    => $view,
        ];
    }
}
