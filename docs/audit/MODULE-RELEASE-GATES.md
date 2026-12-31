# Module Release Gates (session 14; sessions 15–17 updates)
> **WO Phase 7 update (2026-12-31, WO §10.1 — evidence re-base, history
> preserved):** G1's current code-carrying evidence is CI run `52839620894` @
> `da47b6e56d99…` — job `PHP 8.4 / CI4 4.7` with EVERY step success, read
> step-by-step through the Actions jobs API this session (syntax gate, the
> migration gate chain on MySQL 8.4, Run tests, Security harness suite, MySQL
> 8.4 concurrency suite, the CommerceE2E suite, the evidence uploads, composer
> audit record-only, frontend build); the browser smoke's own workflow run
> `52839621043` at the same SHA published check run `163570549239` (64/0/8/2).
> The earlier runs cited below stay listed as history — never counted as new
> application-test evidence. The gate SET is unchanged: G2–G10 remain
> MANUAL-REQUIRED owner halves; the §10.3 reports
> (`COMMERCE-E2E-EVIDENCE-REPORT.md`, `BROWSER-STAGING-SMOKE-REPORT.md`,
> `DEMO-LIVE-SITE-READINESS-REPORT.md`, `OWNER-PENDING-VERIFICATION-REGISTER.csv`)
> are the current evidence pointers.


> **Wave A update (2026-12-28, Audit Wave A — evidence re-base, history
> preserved):** the current code-carrying CI evidence for every gate reference
> below is run `52283553054` @ `9a7f2b8` (Tests 2135/9707 + 37 env-gated
> skips, Security 260/834, MysqlConcurrency 37/2293, migrations:gate
> inventory/pre/post all PASSED, composer audit exit 0, Vite build OK) with the
> docs-only closure pair `52287151418`/`52287151428` @ `6b08565`; the
> MODULE-FLOW-ACCEPTANCE.csv `ci_run` column was refreshed to `52283553054` in
> this batch (test paths and verdicts unchanged — the full suite executed green
> on that run; the older runs cited below remain listed as history, never
> deleted). The agent-side/owner-side distinction is restated: every
> GitHub-verifiable item is agent-side CI evidence — a green CI job is never a
> runtime pass, a skipped/blocked case is never a pass, and the owner-side
> drills of §B–§D stay the owner's alone. Harness posture at this re-base:
> HARN-09 static compose contract PASS with the live exact-pinned-image matrix
> **BLOCKED — REGISTRY ACCESS** (HARN-10; the owner wires `QUAY_USERNAME`/
> `QUAY_TOKEN` repository secrets or runs the owner-side evidence pack with
> `docker login quay.io` — runbook §5); HARN-11 T06 negative-control classifier
> FIXED-CI / AGENT-SIDE COMPLETE (the classified failure modes; HARN-09
> runtime stays OPEN). The 28-module scope view (the ten NO-MODULE-ROOT domains
> + the operating-mode control plane) lives in
> `docs/audit/MODULE-28-MASTER-INVENTORY.md`.

> Part of the module completion audit (owner order "MODULE COMPLETION
> AUDIT — FONTMARKET", 2026-12-22). Canonical owner handoff remains
> `docs/runbooks/WAV-01-HANDOFF.md`; session-15 companions:
> `docs/audit/OWNER-VERIFICATION-CHECKLIST.md` (owner packet §A–§D) and
> `docs/audit/EXTERNAL-INTEGRATION-PLAN.md` (exact procedures). This
> document adds the module-completion view on top, per the audit's
> completion policy: **a module is complete because its required
> behavior is proven, not because its code structure exists.** No
> owner-side status has been changed or marked complete by this
> audit.
>
> **Session-15 changes** (owner order "Owner Decisions, Production
> Integration & Release Readiness", 2026-12-22): G5's posture-flag
> mechanic is now conditional — with `asset.storageAdapter=s3` +
> `asset.scanner=clamd` selected, the posture guard passes WITHOUT
> the flag (ADR-0022/0023, suite-proven); the Asset/Payment/Delivery
> per-module gates below are reshaped into the owner drill set of the
> external integration plan; PayPal's currency capability is CHECKED
> (IDR NOT on PayPal's REST list → DEC-IDR-PAYMENT-ROUTE opened).
>
> **Session-16 changes** (owner order "Session 16 Audit Reconciliation
> & Evidence Consistency", 2026-12-22): G1's evidence cell re-baselined
> to the current code-carrying run with the gate manifest independently
> recounted; the tip-run lineage separated from code-carrying evidence
> (doc-only runs are board-green lineage, never new-application-test
> evidence).
>
> **Session-17 changes** (2026-12-22, ADR-0025): Checkout's per-module
> gate note below records the pre-order payment-route capability
> preflight — a misrouted provider x currency combination can no longer
> reach placement, so the payment-relevant buyer-facing failure
> vocabulary is now domain-specific (the release-gate RELEVANT delta:
> the W4/W6 drill set is unchanged; only the pre-drill fail-closed
> posture moved earlier). G1 refreshed to the session-17 code-carrying
> run.

## 1. Mandatory release conditions (global, all modules)

| # | Condition | Evidence required | Status |
|---|---|---|---|
| G1 | CI green at the release SHA: main suite + named Security suite + composer audit record + migration gate chain on MySQL 8.4 + vite build | Actions run ID + SHA (current code-carrying: `50965150340` @ `9d498ce` — session-17 checkout payment-route safety batch: 1186/4933 + Security 228/701; previous code-carrying `50946738866` @ `359fc72` — 1165/4837 + Security 212/634; gate manifest re-verified session 16 and unchanged session 17 — 31 files / 18 namespaces / 64 tables / 81 FK / 109 unique / history==inventory; tip runs green through the doc-only commits `f4bb30f`/`d9ca847`/`236b1b9`/`a8f73a6` and the session-17 fix commits `1cbbbdd`/`8960f7d`/`1cd7916`; the three session-17 intermediate failing runs `50959887123`/`50962714457`/`50963448598` are kept as honest history — doc-only and intermediate runs are NEVER counted as new-application-test evidence; session-14 runs `50930673550`/`50932609291` are historical) | CI-GREEN (agent) |
| G2 | `composer install --no-dev` from the committed `composer.lock` (ADR-0017) + `php spark list` install-gate probe (ADR-0014) | deploy log | MANUAL-REQUIRED (owner, W6) |
| G3 | `php spark migrate --all` + `migrations:gate inventory\|pre\|post` green (expected 31 files / 18 namespaces / 64 tables / 81 FK / 109 unique / history==inventory) + `migrate:status` no-pending + `RolePermissionSeeder` | gate output archived | MANUAL-REQUIRED (owner, W6) |
| G4 | `.env` production set: `CI_ENVIRONMENT=production`, `database.default.*`, `email.SMTP*` | deploy checklist | MANUAL-REQUIRED (owner, W6) |
| G5 | Posture: `FONTMARKET_ACK_UNSAFE_POSTURE=1` ONLY while `asset.storageAdapter`/`asset.scanner` still select local/noop — with `s3`+`clamd` selected the guard passes WITHOUT the flag and it must be REMOVED (ADR-0022/0023 mechanic, suite-proven) | acknowledgment record / flag absence | MANUAL-REQUIRED (owner, W3) |
| G6 | Scheduler/cron wired and first runs observed: `outbox:process` (1m), `asset:process-queue` (1m), `cart:cleanup` (daily), `order:expire` (5m), `checkout:expire-sessions` (15m), `delivery:expire-grants` (5m), `payment:reconcile` (hourly), `retention:prune-analytics` (daily) | crontab + logs | MANUAL-REQUIRED (owner, W6) |
| G7 | Frontend build: `npm ci && npm run build` (Vite to `public/build/`) | build log | MANUAL-REQUIRED (owner, W6) |
| G8 | Post-deploy smoke: storefront `/`, `/catalog/products`, `/catalog/collections`; login once per role; log tail clean | smoke record | MANUAL-REQUIRED (owner, W6) |
| G9 | Staging load test (k6 smoke 20 VU/5m) with p50/p95/p99 + MySQL backup-restore rehearsal per runbooks | owner verdicts in WAV-01 | MANUAL-REQUIRED (owner, W6) |
| G10 | WAV-01 sign-off: every box initialed with dates; latest green run archived; owner statement recorded in CHECKPOINTS.md | sign-off record | MANUAL-REQUIRED (owner) |

## 2. Per-module gates to COMPLETE (beyond the global set)

| Module | Remaining condition(s) for COMPLETE | Gate type |
|---|---|---|
| Identity | MFA end-to-end enrollment proof + staging login/verification round-trip + real SMTP delivery of verification emails + secret-scanning adoption (W1) | W1 owner half |
| Creator | KYC posture ratified (DEC-014) before payout flows go live; payout execution gated on Finance | TBD (owner PO) |
| License | DEC-012 refund/revocation + DEC-013 taxonomy ratified; policy applied by data/rules, no code invention | TBD (owner PO) |
| Catalog | Staging pagination/cache verification + moderation ops drill | W2/W6 owner |
| Asset | Real S3 + real clamd SELECTED and owner drills green: clean upload → ready; EICAR upload → rejected + never publishable; daemon outage → upload stays quarantined (EXTERNAL-INTEGRATION-PLAN §2–§3); posture flag removed (unneeded with s3+clamd selected) | **W3 (drills)** |
| Search | Staging relevance/perf review on production data | W2 owner |
| Cart | Production-MySQL repricing/concurrency verification | W6 owner |
| Order | Refund policy rides DEC-012 (Payment/Finance) | TBD (owner PO) |
| Checkout | DEC-009 guest-checkout ratification; real-gateway handoff rides Payment W4. Session-17 (ADR-0025): the pre-order payment-route capability preflight refuses misrouted provider x currency combinations BEFORE placement — a buyer-safe refusal vocabulary is now on the confirm surface (nothing for the owner to verify that was not already CI-proven; the W4/W6 drill set is unchanged) | TBD (owner PO) |
| Payment | Session-19: webhook × reconciliation settlement is now SERIALIZED (one shared protocol + schema uniques) with MySQL 8.4 concurrency CI evidence — nothing new for the owner to verify that was not already covered by the drills below. PayPal sandbox drills green (checkout round-trip, webhook verified/duplicate/tampered, refund) — then live base URL + live app verification when going live; **DEC-IDR-PAYMENT-ROUTE decided before live commerce** (IDR is not on PayPal's REST currency list — checked 2026-12-22; session-17's ADR-0025 preflight moved the refusal to the pre-order layer and is the fail-closed half — the route decision remains the owner's) | **W4 (drills + PO)** |
| Delivery | Presigned download drill on staging storage (EXTERNAL-INTEGRATION-PLAN §2 drill 5) + TTL behavior observed | **W3 (drill)** |
| Finance | DEC-008/010/011/012/014 ratifications + real transfer/reconciliation provider evidence | **W4 (policy + provider)** |
| Notification | Real SMTP deliverability + bounce/complaint observability + cron observation | W6 owner |
| Analytics | Retention/consent policy + staging instrumentation depth review | owner policy |
| Promotion | Owner sets first live coupon rules (ADR-0019 posture; campaign/referral/affiliate stay post-MVP) | owner policy |
| Admin | Owner ops drill (audit/users surfaces) | W6 owner |
| Settings | Owner verifies persisted settings on production MySQL (phpunit lane is SQLite by design; MySQL rides the migration gate) | W6 owner |
| Engagement | N/A — POST-MVP (activation = new PO scope; never counted toward MVP completion) | scope |

## 3. Cross-module dependency chains (release order matters)

1. **Commerce chain**: Cart → Checkout → Payment → Order → License →
   Delivery. No live release before Payment's real gateway (DEC-006) is
   integrated and sandbox-proven; every downstream module's live flows
   depend on it.
2. **Asset chain**: Asset upload/scan (W3 real S3+AV) feeds Catalog product
   readiness and Delivery master-file streaming — one storage provider
   decision unblocks three modules.
3. **Finance chain**: Order settlement → Finance payables → payout
   execution — blocked on DEC-010/011/014 ratifications before any live
   payout; Creator's payout profile already encrypted-at-rest (safe to
   collect).
4. **Notification chain**: every module's user-facing email rides the outbox
   worker (`outbox:process` cron) + platform SMTP — Notification is
   release-critical for Identity verification/reset even though it is
   "green" in CI with the fake transport.
5. **Promotion ↔ Checkout/Order**: coupon core spans three modules
   (Promotion evaluation, Checkout session columns, Order redemption slot
   + snapshot) — cross-module schema already respects table ownership;
   live coupon policy is one owner decision for all three.
6. **Security harness**: the named Security CI suite gates authz/IDOR/CSRF/
   rate-limit/security-header regressions for ALL modules — release
   requires it green (it is, run `50946738866` @ `359fc72` —
   Security suite 212 tests / 634 assertions; historical session-14
   evidence run 50930673550).

## 4. Staging & owner verification checklist (consolidated; unchanged set)

- W1: MFA end-to-end, staging header/cookie verification, secret-scanning
  adoption.
- W2: production-MySQL plan review + staging k6 measurements.
- W3: real S3 + real antivirus integration (then posture flag removal).
- W4: unresolved payment/finance/license/KYC business decisions
  (DEC-006/008/010/011/012/013/014).
- W6: staging/production verification + WAV-01 sign-off (§1 G1–G10 above).
- The canonical, authoritative checklist with blanks for owner verdicts:
  `docs/runbooks/WAV-01-HANDOFF.md`.
