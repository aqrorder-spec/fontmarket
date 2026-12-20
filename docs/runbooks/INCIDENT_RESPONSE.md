# INCIDENT RESPONSE Runbook

First-response ladder per symptom class. Every incident ends with a dated
entry in the ops log (owner-side) — what, when, gates used, outcome.

## 1. App down / 5xx burst

1. `tail -100 writable/logs/log-*.log` — find the first `error` stack.
2. If the trace mentions `ProductionPostureGuard` (exit 255):
   the ERN-6 guard fired — storage/scanner posture regressed or the
   acknowledgment env was dropped. Fix the binding or restore the interim
   `FONTMARKET_ACK_UNSAFE_POSTURE=1` consciously.
3. DB unreachable → check MySQL first (`mysqladmin ping`), then the `.env`
   database block; the schema gate (`migrations:gate post`) confirms the
   connection once up.
4. Nothing in logs → php-fpm/nginx error logs; a full disk
   (`df -h`, writable/) is the classic silent killer.

## 2. Payment anomaly (webhook/idempotency suspicion)

1. `php spark payment:reconcile` — the reconciliation command is the
   first responder; its output names the divergent orders.
2. Freeze nothing else: the gateway is sandboxed by design (ADR-0006);
   the append-only ledger + order snapshots hold the truth.
3. Check `audit_logs` for the order id's trail; the webhook idempotency
   lane has its own tests (CP-10) — a divergence here is a bug report
   with payload in hand.

## 3. Cache staleness report (post Phase-6)

1. Confirm the seam (which page shows stale data).
2. The write path SHOULD have invalidated (ADR-0018 §3): if the data came
   from the ADMIN surface (bypassing the commands, e.g. a manual SQL
   edit), that is the expected TTL window — flush now, fix the process.
3. Flush: with the file handler, `rm -rf writable/cache/*` per host;
   with the Redis swap (owner-deployed), `redis-cli --scan --pattern 'fm.*' | xargs redis-cli del`.
4. If a real command missed the invalidation, it is a code bug: file it
   against the namespace table in ADR-0018 (which write feeds which seam).

## 4. Data integrity suspicion

1. Run the gate chain: `migrations:gate inventory && migrations:gate pre
   && migrations:gate post` — counts must match DEPLOYMENT.md's table.
2. Ledger: the reconciliation commands (`payment:reconcile`,
   `finance:reconcile-payouts`) + statement regeneration
   (`finance:generate-statement`) recompute from the append-only source.
3. Worst case: BACKUP_RESTORE.md — the nightly dump + the gate chain is
   the recovery path.
