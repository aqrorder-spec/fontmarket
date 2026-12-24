# SCHEDULER Runbook (Phase-6 "email queue dan scheduler" deliverable)

The queue/outbox commands ship with the repository; the scheduler is the
cron wiring that invokes them. Install these entries as the deploy user's
crontab (OWNER). CI proves each command's behavior; cron proves cadence.

## Cron entries (OWNER)

```cron
# Notification outbox — email queue (the transactional email lane)
* * * * *  php /<path>/spark outbox:process 2>> writable/logs/cron.log

# Asset pipeline — upload processing (quarantine → scan → checksum → versions)
* * * * *  php /<path>/spark asset:process-queue 2>> writable/logs/cron.log

# Asset TTL hygiene — expired pre-completion upload sessions purged WITH
# their staged bytes (STR-005 / AST-DC-01; hourly matches Tasks.php)
0 * * * *  php /<path>/spark asset:purge-sessions 2>> writable/logs/cron.log

# Expiration sweeps (each bounded, idempotent)
*/5 * * * * php /<path>/spark delivery:expire-grants 2>> writable/logs/cron.log
*/5 * * * * php /<path>/spark checkout:expire-sessions 2>> writable/logs/cron.log
*/5 * * * * php /<path>/spark order:expire 2>> writable/logs/cron.log

# Cart abandonment cleanup (hourly is plenty)
0 * * * *  php /<path>/spark cart:cleanup 2>> writable/logs/cron.log

# Retention: analytics events pruning (daily off-peak)
30 2 * * * php /<path>/spark retention:prune-analytics 2>> writable/logs/cron.log
```

Notes:

- Run each entry under the web user's environment (`CI_ENVIRONMENT`
  resolves from `.env`; the spark entry point loads it — see ERN-6: the
  posture guard fires on the spark path too, so the acknowledgment env
  from DEPLOYMENT.md §2.4 applies to cron as well).
- `outbox:process` drains the outbox table rows produced by
  in-request appends; a red cron.log line is the earliest signal of an SMTP
  outage (the outbox keeps the events until delivery succeeds).
- `license:issue-entitlements`, `payment:reconcile`,
  `finance:reconcile-payouts`, and `finance:generate-statement` are
  operator-invoked (they emit audited financial decisions) — do NOT cron
  them; run them per the incident/fine procedures when their queues need
  draining.

## Verifying the wiring (first 24h, OWNER)

1. `grep -c outbox writable/logs/cron.log` — grows every minute.
2. `SELECT COUNT(*) FROM outbox_events WHERE delivered_at IS NULL` —
   oscillates near zero after each run.
3. Each expiration command logs its sweep summary once per cadence.
