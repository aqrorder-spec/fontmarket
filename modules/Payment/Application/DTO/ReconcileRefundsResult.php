<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Typed result of the refund reconciliation scan (P1-RF-02 follow-up —
 * retry & recovery; WP-3/WP-8): the operator-facing counts.
 *
 *   scanned            — open reservations visited (requested|approved);
 *   retryable          — movement unknown AND the provider idempotency
 *                        window safely open (the exact POST replay is
 *                        possible through payment:retry-refund; the scan
 *                        itself replays it too when not dry);
 *   lookupConfirmed    — movement KNOWN (GET-reconcilable) — confirmed
 *                        through the resource lookup when not dry;
 *   resolved           — operations the scan converged (POST replay
 *                        settled + GET-recovery settled);
 *   pendingHeld        — still unresolved after the scan (unknown status,
 *                        live lease, in-flight elsewhere);
 *   manualReviewHeld   — routed to a durable manual-reconciliation case
 *                        (expired window / contradictory resource /
 *                        undocumented provider posture);
 *   alreadyClosed       — terminal before the scan reached them;
 *   failed             — transport/lookup failures surfaced per row
 *                        (the reservation stays open; the scan moves on);
 *   dryRun             — TRUE when no provider call and no state change
 *                        happened at all.
 *
 * @covers PAY-007 P1-RF-02
 */
final class ReconcileRefundsResult
{
    /**
     * @param list<array{refund_ref: string, outcome: string, reason: ?string}> $dispositions
     */
    public function __construct(
        public readonly int $scanned,
        public readonly int $retryable,
        public readonly int $lookupConfirmed,
        public readonly int $resolved,
        public readonly int $pendingHeld,
        public readonly int $manualReviewHeld,
        public readonly int $alreadyClosed,
        public readonly int $failed,
        public readonly bool $dryRun,
        public readonly array $dispositions = [],
    ) {
    }

    /** @return array<string, int|bool> */
    public function toArray(): array
    {
        return [
            'scanned'          => $this->scanned,
            'retryable'        => $this->retryable,
            'lookup_confirmed' => $this->lookupConfirmed,
            'resolved'         => $this->resolved,
            'pending_held'     => $this->pendingHeld,
            'manual_review'   => $this->manualReviewHeld,
            'already_closed'  => $this->alreadyClosed,
            'failed'           => $this->failed,
            'dry_run'          => $this->dryRun,
        ];
    }
}
