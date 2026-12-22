<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Settlement protocol outcome (session-19, F-09/F-10): the three-valued
 * disposition of a payment-succeeded confirmation attempt.
 *
 *   COMMITTED        — the settlement transaction was confirmed COMMITTED;
 *                      effects (verified row, attempt, order, outbox, audit)
 *                      are durable;
 *   ALREADY_SETTLED  — canonical state re-read under the attempt-row lock
 *                      showed the attempt already verified; no writes were
 *                      performed.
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
}
