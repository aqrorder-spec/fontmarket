# SCHEDULER Runbook (Phase-6 "email queue dan scheduler" deliverable)

The queue/outbox commands ship with the repository; the scheduler is the
cron wiring that invokes them. Install these entries as the deploy user's
crontab (OWNER). CI proves each command's behavior AND that the real
`spark` entry can find and run it (PM5-REM-01, PM-AUD-05 PM5-NOT-01: the
commands live in `modules/<M>/Commands/` — the console discovers
`<psr4-root>/Commands/` only — and `app/Config/Events.php` registers the
module services on `pre_command`, the same wiring the web path gets from
`pre_system`; `tests/architecture/SparkCommandDiscoveryTest.php` runs the
real `spark list` against every entry below, and
`tests/mysql-concurrency/OutboxDrainSparkSmokeTest.php` drains one staged
row through the real `php spark outbox:process`); cron proves cadence.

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

0. `php /<path>/spark list | grep -c outbox:process` — answers `1` before
   the first cron tick; `Command not found` in cron.log means discovery
   broke (a command moved out of `modules/<M>/Commands/`, or the
   `pre_command` registration was removed) — fix that first, nothing else
   in this list will move.
1. `grep -c outbox writable/logs/cron.log` — grows every minute.
2. `SELECT COUNT(*) FROM outbox_events WHERE delivered_at IS NULL` —
   oscillates near zero after each run.
3. Each expiration command logs its sweep summary once per cadence.
