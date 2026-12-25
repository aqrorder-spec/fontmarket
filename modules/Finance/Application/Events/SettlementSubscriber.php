<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Events;

use Closure;
use Common\Events\DomainEvent;

/**
 * 'order.paid' finance bridge (FIN-001/002) — the ledger settlement
 * projection subscriber, post-commit via the outbox drain.
 *
 * FIN-CP02/F02 remediation (2026-12-25; docs/plans/
 * 2026-12-25-fin-cp02-f02-subscriber-failure-semantics-remediation.md):
 * the subscriber NO LONGER swallows Throwable. The ONLY production
 * dispatch path is the post-commit OutboxProcessor drain, which catches
 * Throwable per row and retries with bounded exponential backoff
 * (OUTBOX_MAX_ATTEMPTS=5, base 2^attempts) before marking the row
 * terminal 'failed' with last_error — an execution failure is the
 * ROW's failure, visible and replayable, never a silent
 * already-processed lie (FIN-INV-10).
 *
 * Replay-safety (the retry precondition): RecordOrderSettlement is
 * idempotent per (order_id, 'order_settlement') with the
 * ledger_transactions.source_key UNIQUE as the physical backstop
 * (REC-08 committed no-op) — a redelivered row can never double-book.
 *
 * Malformed payloads (no actionable order_id) are dropped with an
 * error log: a malformed event is not retryable — retrying cannot fix
 * the producer, so the attempts budget is not spent on it.
 *
 * The command factory is duck-typed and resolved lazily per dispatch
 * (the Config\Services wiring passes
 * `fn (): object => Services::recordOrderSettlement()`), so the
 * bootstrap cost of the command graph stays paid-on-dispatch and the
 * test seam can substitute doubles.
 */
final class SettlementSubscriber
{
    /**
     * @param Closure(): object $settlement factory resolving the
     *                                         RecordOrderSettlement command at dispatch time
     */
    public function __construct(private readonly Closure $settlement)
    {
    }

    public function __invoke(DomainEvent $event): void
    {
        $payload = $event->payload();
        $orderId = (int) ($payload['order_id'] ?? 0);

        if ($orderId <= 0) {
            log_message('error', '[finance] order.paid event without order_id (dropped).');

            return;
        }

        // F02: NO catch — a settlement failure propagates to the drain's
        // per-row catch (bounded retry, then terminal 'failed' with
        // last_error); manual replay: spark finance:replay-settlement.
        ($this->settlement)()->handle($orderId);
    }
}
