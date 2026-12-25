<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Events;

use Closure;
use Common\Events\DomainEvent;

/**
 * 'finance.refund_processed' finance bridge (FIN-002) — the ledger
 * refund-adjustment projection subscriber, post-commit via the outbox
 * drain (payload: refund_ref / order_id / amount_minor / currency,
 * emitted by the Payment module after a refund is processed).
 *
 * FIN-CP02/F02 remediation (2026-12-25; docs/plans/
 * 2026-12-25-fin-cp02-f02-subscriber-failure-semantics-remediation.md):
 * the subscriber NO LONGER swallows Throwable. The ONLY production
 * dispatch path is the post-commit OutboxProcessor drain, which
 * catches Throwable per row and retries with bounded exponential
 * backoff (OUTBOX_MAX_ATTEMPTS=5, base 2^attempts) before marking the
 * row terminal 'failed' with last_error — an execution failure is the
 * ROW's failure, visible, never a silent already-processed lie
 * (FIN-INV-10).
 *
 * Replay-safety (the retry precondition): RecordRefundAdjustment is
 * idempotent per (refund_ref, 'refund_adjustment') with the
 * ledger_transactions.source_key UNIQUE as the physical backstop
 * (REC-07 committed no-op) — a redelivered row can never double-book.
 * HELD outcomes (P2-RR-08 currency guards, DEC-010 fail-closed scope)
 * are return-0 decisions, NOT failures — they do not throw and are
 * not retried.
 *
 * Malformed payloads (any of refund_ref / order_id / amount_minor /
 * currency missing or non-positive) are dropped with an error log: a
 * malformed event is not retryable — retrying cannot fix the producer.
 *
 * The command factory is duck-typed and resolved lazily per dispatch
 * (the Config\Services wiring passes
 * `fn (): object => Services::recordRefundAdjustment()`), so the
 * bootstrap cost of the command graph stays paid-on-dispatch and the
 * test seam can substitute doubles.
 */
final class RefundAdjustmentSubscriber
{
    /**
     * @param Closure(): object $refundAdjustment factory resolving the
     *                                               RecordRefundAdjustment command at dispatch time
     */
    public function __construct(private readonly Closure $refundAdjustment)
    {
    }

    public function __invoke(DomainEvent $event): void
    {
        $payload     = $event->payload();
        $refundRef   = (string) ($payload['refund_ref'] ?? '');
        $orderId     = (int) ($payload['order_id'] ?? 0);
        $amountMinor = (int) ($payload['amount_minor'] ?? 0);
        $currency    = (string) ($payload['currency'] ?? '');

        if ($refundRef === '' || $orderId <= 0 || $amountMinor <= 0 || $currency === '') {
            log_message('error', '[finance] finance.refund_processed event without a complete payload (dropped).');

            return;
        }

        // F02: NO catch — an adjustment failure propagates to the drain's
        // per-row catch (bounded retry, then terminal 'failed' with
        // last_error).
        ($this->refundAdjustment)()->handle($refundRef, $orderId, $amountMinor, $currency);
    }
}
