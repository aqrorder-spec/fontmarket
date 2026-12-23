<?php

declare(strict_types=1);

namespace Modules\Finance\Config;

/**
 * Finance module tunables — every value that would be a BUSINESS DECISION is
 * a TBD constant, NOT a runtime behavior (DEC-010/DEC-011: commission rate,
 * payout minimum, withholding period and KYC gates are deferred to the
 * Product Owner; the code must work with the defaults below and be
 * revisitable without schema changes).
 *
 * @covers FIN-001 FIN-004
 */
final class FinanceRules
{
    /**
     * Commission rate applied when NO active commission_rules row matches
     * the currency (DEC-010: rules ship EMPTY, so 0 bps = 0% until the
     * Product Owner ratifies real values). The fallback is recorded in the
     * ledger transaction's commission_config_snapshot as
     * {"default": true, "rate_bps": 0} so history stays auditable.
     */
    public const DEFAULT_COMMISSION_BPS = 0; // TBD DEC-010

    /**
     * F-03 (financial P0 wave): the coupon funding policy the Finance
     * settlement/refund lanes recognize — 'platform' (ADR-0019: the
     * platform absorbs the discount; creator payable computes from the
     * UNDISCOUNTED item basis; the subsidy books as promotion_expense).
     * An order carrying a coupon snapshot with any OTHER funding source
     * is HELD from settlement (error log + audit row) — never silently
     * settled as a zero discount.
     */
    public const COUPON_FUNDING_PLATFORM = 'platform';

    /**
     * Minimum payout amount in minor units. 0 = no minimum enforced (TBD
     * DEC-011); RequestPayout only enforces the floor when this is > 0.
     */
    public const PAYOUT_MIN_MINOR = 0; // TBD DEC-011

    /**
     * Withholding period in seconds after a settlement before earnings
     * become payout-eligible. 0 = no withholding (TBD; not enforced by the
     * MVP payable computation — the payable query is time-agnostic).
     */
    public const WITHHOLDING_SECONDS = 0; // TBD

    /**
     * Statement period default (DateInterval spec) for the statement
     * generator when no explicit period is passed. TBD — spark callers pass
     * explicit dates today.
     */
    public const STATEMENT_PERIOD = 'P1M'; // TBD

    /**
     * Age a 'sent' payout transaction must reach before ReconcilePayouts
     * picks it up (provider settlement latency). 0 = reconcile immediately
     * (matches the fake provider, DEC-006/011; PAY-006-analogue window).
     */
    public const RECONCILE_WINDOW_SECONDS = 0; // TBD

    /**
     * Upper bound for a single reconciliation run (spark batch size).
     */
    public const RECONCILE_BATCH_LIMIT = 50;
}
