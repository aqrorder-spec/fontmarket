# Finance — Domain one-pager (module 12, REA-MAP §4.9)

## Purpose
Append-only money ledger + payout workflow for FontMarket (PRD §6.9, FIN-001..006):
who earned what, what the platform withheld, what was refunded, what was paid out.

## Invariants enforced here
- **Invariant 9 (append-only ledger)**: `ledger_entries` has no `updated_at`, and the
  repositories expose **no update/delete** for ledger rows; corrections are new
  `reversal` transactions.
- **Invariant 10 (payout ≤ payable)**: `RequestPayout` compares the amount against
  `PayableQuery` (credits − debits on the creator's accounts) and raises
  `PayoutExceedsPayable`.
- **Invariant 13 (workflow states)**: `PayoutRequestStatus::MAP` via `TransitionGuard`
  — requested→approved|rejected; approved→processed|failed; terminal states frozen.
- **Invariant 6 (idempotency)**: one settlement per (order_id, kind); one refund
  adjustment per (refund_ref, kind); one statement per (creator, period, currency).

## Double-entry shape (per creator, per settlement)
| account | direction | category     | amount           |
|---------|-----------|--------------|------------------|
| creator | credit    | gross_sales  | item gross       |
| creator | debit     | platform_fee | item fee         |
| platform| debit     | gross_sales  | item gross       |
| platform| credit    | platform_fee | item fee         |
| platform| credit    | creator_payable | gross − fee    |

Creator payable = Σ credits − Σ debits = gross − fee − refunds − adjustments − payouts.
Refunds debit `refund` on the creator account (mirrored credit on platform);
payouts debit `payout` the same way.

## Commission at transaction time (FIN-001)
`commission_rules` ships **EMPTY** (DEC-010). At settlement the active rule
(currency-specific > any-currency) — or the `DEFAULT_COMMISSION_BPS = 0` fallback —
is snapshotted as JSON `{rule_id, rate_bps, version}` / `{default:true, rate_bps:0}`
into `ledger_transactions.commission_config_snapshot`; later rule edits never
rewrite history. The **fee amounts** booked are the committed item-level
`fee_minor` values from the Order snapshot (order.fee_minor is the order-level roll-up).

## Subscribes / emits
- Subscribes: `order.paid` → `RecordOrderSettlement`; `finance.refund_processed`
  → `RecordRefundAdjustment` (both guarded: try/Throwable + log, never break the
  dispatching module; manual retries via spark).
- Emits: `finance.payout_requested`, `finance.payout_completed` (transactional outbox).

## TBD (no business decisions coded)
`FinanceRules`: DEFAULT_COMMISSION_BPS=0 (DEC-010), PAYOUT_MIN_MINOR=0 (DEC-011),
WITHHOLDING_SECONDS=0, STATEMENT_PERIOD='P1M', RECONCILE_WINDOW_SECONDS=0.
KYC gating, real provider integration (DEC-006/011) and per-creator refund split
policy are PRD-silent; the refund split is pro-rata by order gross share with the
remainder to the last creator (deterministic, documented in RecordRefundAdjustment).
