<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Authorization\ActorContextFactory;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Application\DTO\RefundView;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch;
use Modules\Payment\Domain\Services\RefundRecoveryVerdict;
use RuntimeException;

/**
 * Manual resolution of a refund recovery case (P1-RF-02 follow-up —
 * retry & recovery; WP-3/WP-8): the SEPARATELY AUTHORIZED command that
 * closes an operation after the operator verified the provider-side
 * history — the decision, the acting operator, and an evidence
 * reference are all captured, and the SAME reservation converges through
 * the canonical finalizer under the F-04 anchor. It NEVER issues a
 * provider call and NEVER creates another refund: the operator's
 * attestation (with evidence) IS the disposition authority.
 *
 * P1-FIN-RR-03 (financial P1 remediation — case lifecycle):
 *
 *   1. LOCK ORDER — payment transaction row FIRST (the F-04 anchor),
 *      then the refund reservation row, then the recovery-case row;
 *      every status the decision depends on is RE-READ under those
 *      locks inside ONE boundary. The pre-transaction reads only
 *      LOCATE the candidate case id — never the decision basis.
 *   2. The case resolves through the CONDITIONAL resolve-if-open
 *      compare-and-set: only the FIRST committed decision can win; a
 *      same-decision replay is an idempotent no-op (no second audit, no
 *      re-run of the finalization effects); a DIFFERENT decision from
 *      a late caller is refused as a typed conflict — the committed
 *      actor, evidence, resolution, and timestamp are never
 *      overwritten.
 *   3. TERMINAL refund decision policy: an operator verdict that
 *      MATCHES the committed terminal status of an already-closed
 *      reservation is the idempotent already-resolved result (healing
 *      any still-open case with the operator's stamps); a CONTRADICTING
 *      verdict is refused (typed terminal-conflict) — the committed
 *      terminal refund is never rewritten to follow a late operator.
 *      P1-FIN-RR-06: an already-RESOLVED case whose persisted
 *      resolution disagrees with the refund's committed terminal
 *      status is the typed integrity conflict (the shared
 *      RefundRecoveryVerdict rule) — never an idempotent success, and
 *      its committed actor/evidence/resolution/timestamp stamps are
 *      never overwritten to force agreement.
 *
 * The case resolves in the SAME commit as the refund transition, the
 * order mutation, the outbox event, and the audit row — one
 * three-valued-commit boundary, never a half-resolved case.
 *
 * FIN-CP02/F06 (2026-12-25; docs/plans/2026-12-25-fin-cp02-f06-f07-
 * authorization-evidence-remediation.md): the operator is an
 * AUTHORIZED PRINCIPAL, not a self-asserted id — before anything else
 * the actor is resolved against the REAL RBAC directory
 * (ActorContextFactory::forUserId: a user that exists) and must hold
 * finance.refunds.process (the 'finance' group / the admin wildcard).
 * An unauthorized or unknown operator is refused fail-closed WITH an
 * audited refusal row — the security check "manual recovery requires
 * actor and evidence" is now ENFORCED, not procedural.
 *
 * @covers PAY-007 P1-RF-02 P1-FIN-RR-03
 */
final class ResolveRefundManually
{
    public function __construct(
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly RefundRepositoryInterface $refunds,
        private readonly RefundRecoveryCaseRepositoryInterface $recoveryCases,
        private readonly FinalizeRefundOperation $finalizer,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param string $refundRef   the operation whose recovery case resolves
     * @param int    $actorId    the operator (captured on the case + audit)
     * @param string $decision   'processed' | 'rejected'
     * @param string $evidenceRef the operator's evidence reference (opaque, e.g. a provider history id)
     *
     * @throws RuntimeException no case / no such operation / bad decision / missing evidence
     * @throws RefundCorrelationMismatch contradicting a committed verdict (the refund's or the case's)
     */
    public function handle(string $refundRef, int $actorId, string $decision, string $evidenceRef): RefundView
    {
        // F06 (FIN-CP02): the OPERATOR GATE — the self-asserted CLI
        // actor is resolved against the real RBAC directory BEFORE any
        // other work. An unknown id (no principal) or a principal
        // without finance.refunds.process is refused fail-closed, with
        // an audited refusal: the operator's attestation is the
        // disposition authority, so the authority itself is now
        // verified, not assumed.
        $operator = ActorContextFactory::forUserId($actorId);

        if ($operator === null || ! Authorizer::forActor($operator)->can(Permissions::FINANCE_REFUNDS_PROCESS)) {
            log_message(
                'error',
                '[payment] manual resolution REFUSED for refund "{ref}": operator #{id} is not an authorized principal (finance.refunds.process required).',
                ['ref' => $refundRef, 'id' => $actorId],
            );

            $this->audit->record(
                'payment.manual_resolution_refused_unauthorized',
                'user',
                $actorId,
                [
                    'refund_ref' => $refundRef,
                    'operator_id' => $actorId,
                    'required_permission' => Permissions::FINANCE_REFUNDS_PROCESS,
                    'correlation' => 'payment.manual_resolution',
                ],
            );

            throw new RuntimeException(sprintf(
                'Operator #%d is not an authorized principal for manual refund resolution (finance.refunds.process required — the finance group or the admin wildcard).',
                $actorId,
            ));
        }

        $refundRef = trim($refundRef);

        if (! in_array($decision, [RefundRecoveryCase::RESOLUTION_PROCESSED, RefundRecoveryCase::RESOLUTION_REJECTED], true)) {
            throw new RuntimeException(sprintf(
                'The manual resolution decision must be "%s" or "%s" — "%s" is not a disposition.',
                RefundRecoveryCase::RESOLUTION_PROCESSED,
                RefundRecoveryCase::RESOLUTION_REJECTED,
                $decision,
            ));
        }

        $evidenceRef = trim($evidenceRef);

        if ($evidenceRef === '') {
            throw new RuntimeException('The manual resolution requires an evidence reference (the provider-side verification anchor).');
        }

        // (1) Advisory reads — CANDIDATES ONLY: locate the operation and
        // its case id. Never the decision basis (the locked re-reads
        // below decide; a pre-transaction snapshot cannot).
        $advisory = $this->refunds->findByReference($refundRef);

        if ($advisory === null) {
            throw new RuntimeException(sprintf('Refund "%s" does not exist.', $refundRef));
        }

        $candidate = $this->recoveryCases->findForRefund((int) $advisory->id);

        if ($candidate === null) {
            throw new RuntimeException(sprintf('Refund "%s" carries no recovery case to resolve.', $refundRef));
        }

        $to = RefundStatus::from($decision);

        // (2) The resolution boundary: F-04 lock order — payment
        // transaction row FIRST, then the refund reservation row, then
        // the recovery case row — with every decision input re-read
        // under the locks; the canonical finalizer (nested) joins the
        // SAME commit.
        return AtomicTransaction::run(
            'refund_recovery_cases#' . $refundRef,
            function () use ($refundRef, $actorId, $decision, $evidenceRef, $candidate, $to): RefundView {
                $transaction = $this->transactions->lockForUpdate((int) $candidate->paymentTransactionId);

                if ($transaction === null) {
                    throw new RuntimeException(sprintf(
                        'payment_transactions#%d vanished before the manual resolution.',
                        $candidate->paymentTransactionId,
                    ));
                }

                $refund = $this->refunds->lockByReference($refundRef);

                if ($refund === null) {
                    throw new RuntimeException(sprintf('Refund "%s" vanished before the manual resolution.', $refundRef));
                }

                // (3) The case RE-READ under its own lock — the canonical
                // state (a racing lane may have resolved it already).
                $case = $this->recoveryCases->lockForUpdate((int) $candidate->id);

                if ($case === null) {
                    throw new RuntimeException(sprintf('Recovery case #%d vanished before the manual resolution.', $candidate->id));
                }

                // (4) The TERMINAL refund decision policy: a closed
                // reservation answers its committed verdict — the late
                // operator may agree (idempotent) or be refused
                // (typed conflict), never rewrite it.
                if ($refund->statusValue() !== RefundStatus::REQUESTED->value
                    && $refund->statusValue() !== RefundStatus::APPROVED->value
                ) {
                    $terminal = $refund->statusValue();

                    $contradicts = ($terminal === RefundStatus::PROCESSED->value && $decision === RefundRecoveryCase::RESOLUTION_REJECTED)
                        || ($terminal === RefundStatus::REJECTED->value && $decision === RefundRecoveryCase::RESOLUTION_PROCESSED);

                    if ($contradicts) {
                        throw RefundCorrelationMismatch::forReason('manual-resolution-terminal-conflict', $refund->refundRef);
                    }

                    // P1-FIN-RR-06 §B.3: an already-RESOLVED case must
                    // AGREE with the refund's committed terminal verdict
                    // (the shared RefundRecoveryVerdict rule) — a
                    // disagreeing persisted resolution is the typed
                    // integrity conflict, never an idempotent success:
                    // the refund row and its case are the SAME operation
                    // and may never carry conflicting terminal verdicts.
                    // The committed stamps are never overwritten to force
                    // agreement.
                    if (! $case->isOpen()) {
                        RefundRecoveryVerdict::assertCaseAgreesWithTerminalRefund($refund, $case);

                        // The matching pair: the idempotent
                        // already-resolved answer — no audit, no event,
                        // no stamp rewrite.
                        return new RefundView(
                            refundId: (int) $refund->id,
                            refundRef: $refund->refundRef,
                            orderId: (int) $refund->orderId,
                            amountMinor: $refund->amountMinor,
                            currency: $refund->currency,
                            status: $terminal,
                            processedAt: $refund->processedAt,
                        );
                    }

                    // Idempotent same-verdict: an OPEN case (a legacy
                    // inconsistency — the reservation closed before its
                    // case did) resolves with the OPERATOR's stamps.
                    $resolved = $this->recoveryCases->resolveIfOpen(
                        (int) $case->id,
                        $decision,
                        $actorId,
                        $evidenceRef,
                        $this->clock->nowString(),
                    );

                    if ($resolved === 'conflict') {
                        // An already-committed DIFFERENT decision stands.
                        throw RefundCorrelationMismatch::forReason('manual-resolution-case-conflict', $refund->refundRef);
                    }

                    if ($resolved === 'resolved') {
                        $this->audit->record(
                            'payment.refund_recovery_resolved',
                            'refund',
                            (int) $refund->id,
                            [
                                'refund_ref'   => $refund->refundRef,
                                'resolution'   => $decision,
                                'evidence_ref'  => $evidenceRef,
                                'actor_id'     => $actorId,
                                'note'         => 'the reservation was already closed by a converging lane; the operator\'s agreeing verdict closed the case',
                            ],
                        );
                    }

                    return new RefundView(
                        refundId: (int) $refund->id,
                        refundRef: $refund->refundRef,
                        orderId: (int) $refund->orderId,
                        amountMinor: $refund->amountMinor,
                        currency: $refund->currency,
                        status: $terminal,
                        processedAt: $refund->processedAt,
                    );
                }

                // (5) The OPEN reservation: anchor validation against the
                // LOCKED transaction (unchanged semantics).
                if ((int) $refund->paymentTransactionId !== (int) $transaction->id
                    || $refund->provider !== $transaction->provider
                    || $transaction->statusValue() !== 'verified'
                ) {
                    throw RefundCorrelationMismatch::forReason('manual-resolution-anchor', $refund->refundRef);
                }

                // (6) The case resolves FIRST — the conditional
                // compare-and-set with the OPERATOR's stamps (the
                // finalizer's own convergence below finds it resolved and
                // never re-stamps it): the first committed decision wins.
                $resolved = $this->recoveryCases->resolveIfOpen(
                    (int) $case->id,
                    $decision,
                    $actorId,
                    $evidenceRef,
                    $this->clock->nowString(),
                );

                if ($resolved === 'conflict') {
                    // A racing operator committed a DIFFERENT decision:
                    // theirs stands — never an overwrite, never a
                    // half-resolved case.
                    throw RefundCorrelationMismatch::forReason('manual-resolution-case-conflict', $refund->refundRef);
                }

                // (7) The SAME reservation converges through the canonical
                // finalizer — the movement id the row already carries (an
                // unknown movement stays unknown: the operator's evidence
                // is the authority, never a guessed provider id). The
                // same-decision replay lands as the finalizer's terminal
                // no-op: no second order mutation, no second event.
                $view = $this->finalizer->finalize(new FinalizeRefund(
                    refundRef: $refund->refundRef,
                    paymentTransactionId: (int) $transaction->id,
                    providerRefundId: $refund->providerRefundId ?? '',
                    to: $to,
                    origin: 'manual-resolution',
                ));

                // (8) ONE audit row — only when THIS call resolved the
                // case (the same-decision replay duplicates nothing).
                if ($resolved === 'resolved') {
                    $this->audit->record(
                        'payment.refund_recovery_resolved',
                        'refund',
                        (int) $refund->id,
                        [
                            'refund_ref'   => $refund->refundRef,
                            'resolution'   => $decision,
                            'evidence_ref'  => $evidenceRef,
                            'actor_id'     => $actorId,
                        ],
                    );
                }

                return $view;
            },
        );
    }
}
