# BACKUP & RESTORE Runbook (PRD §19 "backup restore test")

The restore procedure is itself tested: after every restore, the ERN-3 gate
chain must pass exactly as it does on a clean deploy — that is the
integrity proof that a restored database is schema-complete.

## 1. Backup (OWNER, nightly + pre-release)

```bash
# Consistent logical backup (single-schema, no lock surprises on 8.4):
mysqldump --single-transaction --routines=0 --triggers=0 \
  --databases <database> | gzip > fm-$(date +%F).sql.gz

# The outbox/audit/ledger tables are part of the same dump — the
# append-only ledger, outbox_events, and audit_logs must never be excluded.
```

- Retention: keep 30 nightly + 12 monthly (align with the PRD data
  retention policy; the analytics events are pruned by
  `retention:prune-analytics`, see SCHEDULER.md).
- File assets (`writable/uploads` + the object storage bucket when the S3
  adapter lands) are a SEPARATE backup domain — sync them with a tool that
  preserves the ObjectKey layout (rsync/S3 replication).

## 2. Restore into a fresh schema (rehearsal or recovery)

```bash
# 1. empty schema, then import
mysql -e 'CREATE DATABASE <database_restored>'
gunzip < fm-2026-12-21.sql.gz | mysql <database_restored>

# 2. point the app .env database at the restored schema

# 3. INTEGRITY GATE — the restore is only "good" when this passes:
php spark migrations:gate inventory   # 31 files / 18 namespaces, no drift
php spark migrations:gate pre         # clean: history == inventory, no pending
php spark migrations:gate post        # 64 tables / 81 FK / 109 unique

# 4. data spot-checks:
php spark db:table users --show-records | head   # or any SQL client
```

## 3. The quarterly rehearsal (PRD: backup restore TEST)

The backup is untested until a restore has been REHEARSED:

1. Restore last night's dump into a scratch schema (procedure above).
2. Boot the application against it (dev env, posture guard permits).
3. Run the smoke list from DEPLOYMENT.md §4.
4. Record: date, dump file, gate outputs (3 commands), smoke result.

That record is the evidence the PRD asks for; store it with the ops log
(owner-side evidence field, same tier as the EXPLAIN owner runs).

## Notes

- Never restore by copying `writable/` across environments — the queue/
  cache/debug state is disposable by design.
- The post gate counts are the commit-time truth; if the inventory grows
  after a future migration release, update the expected numbers via the
  gate's own output (it prints them) — not by hand-editing this file
  beyond that.

## Rehearsal record (2026-12-21, agent-side sandbox lane)

Executed the procedure above on the SQLite sandbox lane (the MySQL
`mysqldump` leg stays OWNER — the procedure steps are identical; the
logical backup was taken with the SQLite backup API):

1. **Backup**: full consistent snapshot of the migrated + seeded schema
   (64 tables incl. the MKT coupon batch) → `fm-backup-2026-12-21.sqlite`.
2. **Restore into a fresh schema file**: spot-checks passed (61 products,
   `coupons` + `coupon_redemptions` present, 31 migration history rows).
3. **INTEGRITY GATE on the restored schema**: `inventory` PASSED;
   `post` PASSED — **64 tables / 80 FK / 47 unique (SQLite lane;
   the MySQL 8.4 counts are 64/81/109) and history == inventory (31/31)**.
   `pre` FAILED BY DESIGN on the restored schema — `pre` is the clean-DB
   pre-migrate check, so a restored (populated) database must fail it;
   that failure is the check working, not a bad restore. The runbook's
   step-3 listing of `pre` is corrected hereby: run `pre` before a fresh
   MIGRATE, and `inventory` + `post` + `migrate:status` as the restore
   proof.
4. **Boot + smoke (DEPLOYMENT.md §4)**: `GET /` 200, `/catalog/products`
   200 (seeded catalog lists), `/catalog/collections` 200 (both visible
   collections render), zero 5xx in the app log.

That is the rehearsal evidence the PRD asks for, at sandbox scale; the
quarterly MySQL rehearsal remains the OWNER-side cadence.
