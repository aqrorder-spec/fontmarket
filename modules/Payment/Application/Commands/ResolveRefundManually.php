<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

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
 * Precondition posture (all validated inside one boundary):
 *   - the refund operation carries an OPEN recovery case;
 *   - the reservation is still OPEN (requested|approved);
 *   - the decision is 'processed' (the operator verified the movement
 *     happened) or 'rejected' (the operator verified it never did).
 *
 * The case resolves in the SAME commit as the refund transition, the
 * order mutation, the outbox event, and the audit row — one
 * three-valued-commit boundary, never a half-resolved case.
 *
 * @covers PAY-007 P1-RF-02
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
     * @throws RuntimeException no open case / no such operation / the reservation is closed / bad decision
     */
    public function handle(string $refundRef, int $actorId, string $decision, string $evidenceRef): RefundView
    {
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

        // (1) Advisory read: the open case + the reservation.
        $advisory = $this->refunds->findByReference($refundRef);

        if ($advisory === null) {
            throw new RuntimeException(sprintf('Refund "%s" does not exist.', $refundRef));
        }

        $case = $this->recoveryCases->findForRefund((int) $advisory->id);

        if ($case === null || ! $case->isOpen()) {
            throw new RuntimeException(sprintf('Refund "%s" carries no OPEN recovery case to resolve.', $refundRef));
        }

        // (2) The resolution boundary: F-04 anchor order (payment
        // transaction row FIRST), the refund row by exact reference, the
        // case, and the canonical finalizer — ONE commit.
        $to = RefundStatus::from($decision);

        $view = AtomicTransaction::run(
            'refund_recovery_cases#' . $refundRef,
            function () use ($refundRef, $actorId, $decision, $evidenceRef, $case, $to): RefundView {
                // F-04: the payment-transaction anchor FIRST.
                $transaction = $this->transactions->lockForUpdate((int) $case->paymentTransactionId);

                if ($transaction === null) {
                    throw new RuntimeException(sprintf(
                        'payment_transactions#%d vanished before the manual resolution.',
                        $case->paymentTransactionId,
                    ));
                }

                $refund = $this->refunds->lockByReference($refundRef);

                if ($refund === null) {
                    throw new RuntimeException(sprintf('Refund "%s" vanished before the manual resolution.', $refundRef));
                }

                if ($refund->statusValue() !== RefundStatus::REQUESTED->value
                    && $refund->statusValue() !== RefundStatus::APPROVED->value
                ) {
                    // Someone (a webhook, a racing retry) closed the
                    // reservation while the operator was verifying: the
                    // canonical state won — only the case closes now.
                    $this->recoveryCases->resolve(
                        (int) $case->id,
                        $decision,
                        $actorId,
                        $evidenceRef,
                        $this->clock->nowString(),
                    );

                    $this->audit->record(
                        'payment.refund_recovery_resolved',
                        'refund',
                        (int) $refund->id,
                        [
                            'refund_ref' => $refund->refundRef,
                            'resolution' => $decision,
                            'evidence_ref' => $evidenceRef,
                            'actor_id'    => $actorId,
                            'note'        => 'the reservation was already closed by a converging lane; only the case resolved',
                        ],
                    );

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

                if ((int) $refund->paymentTransactionId !== (int) $transaction->id
                    || $refund->provider !== $transaction->provider
                    || $transaction->statusValue() !== 'verified'
                ) {
                    throw RefundCorrelationMismatch::forReason('manual-resolution-anchor', $refund->refundRef);
                }

                // (3) The case resolves FIRST inside the boundary (the
                // finalizer's nested AtomicTransaction joins this commit).
                $this->recoveryCases->resolve(
                    (int) $case->id,
                    $decision,
                    $actorId,
                    $evidenceRef,
                    $this->clock->nowString(),
                );

                // (4) The SAME reservation converges through the canonical
                // finalizer — the movement id the row already carries (an
                // unknown movement stays unknown: the operator's evidence
                // is the authority, never a guessed provider id).
                $view = $this->finalizer->finalize(new FinalizeRefund(
                    refundRef: $refund->refundRef,
                    paymentTransactionId: (int) $transaction->id,
                    providerRefundId: $refund->providerRefundId ?? '',
                    to: $to,
                    origin: 'manual-resolution',
                ));

                $this->audit->record(
                    'payment.refund_recovery_resolved',
                    'refund',
                    (int) $refund->id,
                    [
                        'refund_ref'  => $refund->refundRef,
                        'resolution'  => $decision,
                        'evidence_ref' => $evidenceRef,
                        'actor_id'    => $actorId,
                    ],
                );

                return $view;
            },
        );

        return $view;
    }
}
