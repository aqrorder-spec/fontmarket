# WAV-01 — Owner Verification & Go-Live Handoff Packet

**What this is**: the single checklist consolidating EVERY owner-side
verification field the PRD, the external review and the runbooks named.
Everything agent-side (code, tests, CI evidence, sandbox rehearsals) is
CLOSED; `DONE` per the evidence tiers requires exactly the items below,
executed by the owner on real infrastructure. Work through it top to
bottom; each row says what to run and where the evidence lives.

**Current evidence tier of the repository**: CI-passed (GitHub Actions
run `50797013040` on main `f1b1008`, 2026-12-21: 1075 tests / 4563
assertions on MySQL 8.4, migration gate chain green — 31-file inventory /
64 tables / 81 FK / 109 unique / history==inventory, vite build green).

## 1. Environment & deploy (DEPLOYMENT.md)

- [ ] Provision PHP 8.4 + MySQL 8.4 + web server + PHP-FPM host.
- [ ] `composer install --no-dev` from the committed `composer.lock`
      (ADR-0017) + `php spark list` install-gate probe (ADR-0014).
- [ ] `.env`: `CI_ENVIRONMENT=production`, MySQL `database.*`,
      `app.baseURL`, SMTP sender credentials.
- [ ] `php spark migrate --all` → `migrations:gate inventory|post` green
      (expected: 31 files / 18 namespaces; 64 tables / 81 FK / 109 unique).
- [ ] `php spark db:seed RolePermissionSeeder` (baseline roles; config
      matrix asserted, zero DB writes).
- [ ] `npm ci && npm run build` (Vite output to `public/build/`).
- [ ] Post-deploy smoke (5 minutes): storefront `/`, `/catalog/products`,
      `/catalog/collections`; log in once per role; `tail -f
      writable/logs/log-*.log` shows no `error` lines.

## 2. Interim posture acknowledgments (explicit, never silent)

- [ ] `FONTMARKET_ACK_UNSAFE_POSTURE=1` while the S3 storage adapter and
      the real AV scanner remain deferred (ERN-6 guard refuses to boot
      production otherwise; ADR-0007 / STR-006). Remove the flag the day
      the real adapters land.
- [ ] Cache handler: file cache is the ADR-0018 MVP posture; set
      `handler = 'redis'` when the Redis host exists (same swap posture
      as S3 — config-only, no code change).

## 3. Owner-run evidence fields (the PRD §15.4/§19 set)

- [ ] **Load test on staging** (LOAD_TESTING.md): k6 smoke 20 VU / 5m —
      record p50/p95/p99, failed rate, req/s + host CPU/DB/cache. The
      agent-side sandbox rehearsal (2026-12-21) passed both gates at
      failed 0.0% / p95 109.5 ms — it proves the read path, not staging
      capacity. Owner verdict: __________
- [ ] **Backup-restore rehearsal on MySQL** (BACKUP_RESTORE.md §3):
      quarterly, runbook steps + gate outputs + smoke result. The
      agent-side SQLite rehearsal (2026-12-21) is recorded in the
      runbook; the MySQL dump/restore leg is the owner's. Date +
      result: __________
- [ ] **EXPLAIN owner fields**: every named hot statement is now
      suite-produced (session 9); no owner-run EXPLAIN remains.
- [ ] **Scheduler cron wiring** (SCHEDULER.md): queue processor,
      asset-queue, retention prune, sweeps — `crontab` installed and
      first runs observed. __________
- [ ] **MySQL 8.4 gate counts**: record the production post-gate output
      (should match 64/81/109 at this commit; any drift fails the gate —
      update the runbook numbers from the gate's own output, never by
      hand). __________

## 4. Product decisions still owner-gated (PRD language)

- [ ] Coupon live policy: first production coupon rules (the admin
      surface is at `/admin/promotions/coupons`; ADR-0019 records the
      platform-funded discount posture).
- [ ] Any further §6.10 MKT items (campaign pages, abandoned-cart mail,
      referral/affiliate) — still post-MVP, unchanged.
- [ ] Commission/fee/tax TBDs (DEC-008/DEC-010) ratification.
- [ ] KYC/withholding/payout policy TBDs (FIN).

## 5. Final WAV-01 sign-off

- [ ] Every box above initialed with dates; run `git log --oneline -5`
      and archive the latest green CI run id with the sign-off.
- [ ] Owner statement recorded in CHECKPOINTS.md (the `DONE` tier per
      the evidence-tier ladder: authored → local → CI-passed →
      **owner-verified**).
