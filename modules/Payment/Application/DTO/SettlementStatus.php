<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Settlement protocol outcome (session-19, F-09/F-10; F-02 financial P0
 * wave): the dispositions of a payment-succeeded confirmation attempt.
 *
 *   COMMITTED        — the settlement transaction was confirmed COMMITTED;
 *                      effects (verified row, attempt, order, outbox, audit)
 *                      are durable;
 *   ALREADY_SETTLED  — canonical state re-read under the attempt-row lock
 *                      showed the attempt already verified; no writes were
 *                      performed;
 *   LATE_RECOVERY    — F-02: the provider captured money against an
 *                      INELIGIBLE order (expired/cancelled/...). The
 *                      verified transaction row + a durable
 *                      payment_late_recoveries case are committed — the
 *                      capture is NEVER a normal successful payment (no
 *                      markPaid, no payment.succeeded event, no finance
 *                      settlement). The deterministic recovery workflow
 *                      (spark payment:late-recovery) owns the disposition.
 *
 * Failures are NOT part of the enum: the settlement command surfaces them
 * as typed SettlementFailure exceptions (rollback / refused / ambiguous
 * commit), so callers can never mistake a failed settlement for a
 * successful one.
 */
enum SettlementStatus
{
    case COMMITTED;

    case ALREADY_SETTLED;

    case LATE_RECOVERY;
}
