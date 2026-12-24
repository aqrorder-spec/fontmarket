<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use DateTimeImmutable;
use Modules\Payment\Application\DTO\ReconcileRefundsResult;
use Modules\Payment\Application\DTO\RetryRefundOutcome;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Services\RefundRetryPolicy;
use Common\Time\Clock;

/**
 * The refund reconciliation scan (P1-RF-02 follow-up — retry & recovery;
 * WP-3): walk the OPEN refund reservations (requested|approved, oldest
 * first, bounded) through the SAME §3.2 state-decision table the retry
 * command owns — known movement -> GET-only recovery; unknown movement +
 * safely-open idempotency window -> the exact POST replay; expired /
 * undocumented window -> the durable manual-reconciliation case (never
 * a blind POST). It SHARES RetryRefundOperation's per-operation walk, so
 * no second decision implementation can drift from the first.
 *
 * DRY-RUN classifies ONLY: no provider call of ANY kind (not even the
 * non-mutating GET), no lease claim, no state change — the counts are
 * the operator's preview of what the live scan would do.
 *
 * Never a new refund row; never an amount-based selection; a per-row
 * transport failure surfaces as `failed` and the scan moves on (the
 * reservation stays open — the conservative posture).
 *
 * @covers PAY-007 P1-RF-02
 */
final class ReconcileRefunds
{
    public const DEFAULT_LIMIT = 100;

    public function __construct(
        private readonly RefundRepositoryInterface $refunds,
        private readonly RefundRecoveryCaseRepositoryInterface $recoveryCases,
        private readonly RetryRefundOperation $retry,
        private readonly RefundRetryPolicy $policy,
        private readonly Clock $clock,
    ) {
    }

    public function reconcile(int $limit = self::DEFAULT_LIMIT, bool $dryRun = false): ReconcileRefundsResult
    {
        $limit = max(1, min($limit, 1000));

        $rows = $this->refunds->listOpenForReconciliation($limit);

        $scanned = $retryable = $lookupConfirmed = $resolved = $pendingHeld = 0;
        $manualReviewHeld = $alreadyClosed = $failed = 0;
        $dispositions = [];

        foreach ($rows as $refund) {
            if ($dryRun) {
                [$outcome, $reason] = $this->classify($refund);

                match ($outcome) {
                    'retryable'       => $retryable++,
                    'lookup-confirmed' => $lookupConfirmed++,
                    'manual-review'    => $manualReviewHeld++,
                    'already-closed'   => $alreadyClosed++,
                    default            => $pendingHeld++,
                };
            } else {
                try {
                    $result = $this->retry->handle($refund->refundRef);
                    $outcome = $result->outcome;
                    $reason   = $result->reason;
                } catch (GatewayUnavailable) {
                    $outcome = 'unavailable';
                    $reason   = 'provider transport failure';
                }

                switch ($outcome) {
                    case RetryRefundOutcome::RETRIED:
                        $retryable++;
                        $resolved++;
                        break;
                    case RetryRefundOutcome::RECOVERED:
                        $lookupConfirmed++;
                        $resolved++;
                        break;
                    case RetryRefundOutcome::UNRESOLVED:
                    case RetryRefundOutcome::ALREADY_IN_PROGRESS:
                        $pendingHeld++;
                        break;
                    case RetryRefundOutcome::ALREADY_CLOSED:
                        $alreadyClosed++;
                        break;
                    case RetryRefundOutcome::MANUAL_REVIEW:
                        $manualReviewHeld++;
                        break;
                    default:
                        $failed++;
                        break;
                }
            }

            $dispositions[] = [
                'refund_ref' => $refund->refundRef,
                'outcome'    => $outcome,
                'reason'    => $reason ?? null,
            ];
        }

        return new ReconcileRefundsResult(
            scanned: count($rows),
            retryable: $retryable,
            lookupConfirmed: $lookupConfirmed,
            resolved: $resolved,
            pendingHeld: $pendingHeld,
            manualReviewHeld: $manualReviewHeld,
            alreadyClosed: $alreadyClosed,
            failed: $failed,
            dryRun: $dryRun,
            dispositions: $dispositions,
        );
    }

    /**
     * The dry-run classification (NO provider I/O, NO state change): the
     * §3.2 decision table applied to the persisted row alone.
     *
     * @return array{0: string, 1: ?string} [outcome, reason]
     */
    private function classify(Refund $refund): array
    {
        if ($refund->providerRefundId !== null) {
            return ['lookup-confirmed', 'known movement — GET-reconcilable'];
        }

        $now = new DateTimeImmutable($this->clock->nowString());

        if ($refund->statusValue() === RefundStatus::APPROVED->value) {
            return ['manual-review', 'approved without a recorded movement id'];
        }

        $firstRequestAt = $refund->firstProviderRequestAt ?? $refund->createdAt;

        if (! $this->policy->replayWindowIsOpen(
            $firstRequestAt !== null ? new DateTimeImmutable($firstRequestAt) : null,
            $now,
        )) {
            return ['manual-review', 'idempotency window expired (or undocumented) with an unknown movement id'];
        }

        return ['retryable', 'the exact POST replay is safely possible'];
    }
}
