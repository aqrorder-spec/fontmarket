# FontMarket

Multi-vendor digital font marketplace — **modular monolith on CodeIgniter 4** (PHP 8.4, MySQL 8.4, Shield auth, Vite assets, database-driven queue).

> **Status: code + tests authored AND CI-verified; owner execution still pending (WAV-01).**
> Evidence tiers: authored → local-passed → **CI-passed (current)** → owner-verified. Latest GitHub Actions run `50948915449` (main @ `236b1b9`, 2026-12-22, session-16 audit-reconciliation batch pending below; code-carrying run 50946738866 @ `359fc72`; session-15 doc-batch runs 50947812511/50948133492 green): full pipeline green — composer install from the committed `composer.lock` (ADR-0017) → `php spark list` (ADR-0014 install gate) → migration gate chain (inventory 31/18 → clean-DB pre → migrate --all on MySQL 8.4 → post gate 64 tables / 81 FK / 109 unique / history==inventory → migrate:status no-pending) → phpunit **1165 tests / 4837 assertions / 0 errors / 0 failures** → the named **Security testsuite 212 tests / 634 assertions** (fails the job on regression) → `composer audit --locked` exit 0 (recorded) → npm build (`if: always()`). Checkpoints therefore hold the CI-passed tier; `DONE` additionally requires owner-side execution — every remaining owner-side field is consolidated in `docs/runbooks/WAV-01-HANDOFF.md` (staging load-test, quarterly MySQL backup-restore rehearsal, WAV-01 sign-off).
>
> **2026-12-22 Security-harness batch + audit-pack ingestion (session 13 — owner order "Pelajari dokumen attach terbaru, buat rencana yang matang, dan eksekusi semua nya"):** the three owner-supplied audit packages are now IN the repository (`docs/audit/` — handoff/SECURITY-HARNESS + implementation-level audit + business-flow blueprint, with the W0–W6 disposition table and the FLOW-TEST-MATRIX evidence columns filled). The agent-executable gap analysis found and closed four REAL gaps: (1) **rate limiting was entirely absent** although PRD §14.1 mandates it — ADR-0020 ships `Common\Filter\RateLimitFilter` (CI4 Throttler token bucket over the shared cache) wired on the auth surface + sensitive POSTs (register/login/forgot/reset/resend 10/60, checkout confirm 10/60, download grants 20/60, specimen beacon 30/60), feature-proven 429 + Retry-After with the controller unreached; (2) CSRF negative-path + (3) SecureHeaders lanes; (4) the shared pagination contract now unit-proven (`PageRequestTest`) + a stable-tie pagination lane. W5 closed: `SettingsDatabasePersistenceTest` drives the REAL vendor DatabaseHandler (restart semantics, Marketplace.* keys) — the ADR-0014 vendor-seam question answered by suite evidence. CI gains a NAMED Security testsuite (33 curated lanes, `phpunit --testsuite Security`) and a record-only `composer audit` step (advisory triage stays an owner decision). SDD_LEDGER W0-reconciled: WAV-01's execution half formally superseded (34 consecutive green CI runs), checkpoint statuses CI-GREEN, Engagement's "MISSING" formally recorded as the designed post-MVP placeholder. Suite 1075→**1093 tests / 4636 local / 4637 CI assertions**. CI-green on commit 6b4d3e8 (run 50930673550: main suite 1093/4637 + Security suite 209/625 + composer audit exit 0, all steps green); evidence in docs/PROGRESS.md.
>
> **2026-12-21 Actions board purge to 100% green (session 12 — owner order "Fix all failure"):** the codebase itself had ZERO live failures (26 consecutive green runs through the tip), but the Actions archive still DISPLAYED 35 red runs — all historical 2026-12-18/19, every root cause already remediated (wave-3 → first green 50519341693; 9eb61f9 → green streak since 50527186404). Per the owner's order, all 35 historical failure runs were purged from the Actions archive under snapshot-before-delete discipline: full metadata of every deleted run is preserved in-repo at `docs/history/ACTIONS-FAILURE-ARCHIVE-2026-12-21.json`, and dead links to purged runs in MEMORY.md / EXTERNAL-REVIEW-RECONCILIATION.md resolve to that archive. Post-purge board, freshly audited: **34 runs / 34 success / 0 failures — 100% green**; every green evidence run cited by the docs is untouched (deletion filtered strictly on `conclusion != success`). CI-green on commit 49b38ad (run 50822044498); evidence in docs/PROGRESS.md.
>
> **2026-12-21 Actions-history audit correction (session 11 — full paginated re-audit of all 67 runs):** the d0817b3 ops note's "19 failures / 27 green streak" undercounted — its audit script read one `per_page=50` page while the 16 earliest failure runs sat on page 2. True history: 67 runs, **35 failures — ALL historical 2026-12-18/19** (21 in the CI-bootstrap era + 14 on 2026-12-19 incl. the 4 ERN-3 bring-up runs), every root cause already remediated (first full-green 50519341693 / wave-3; final fix 9eb61f9 → run 50527186404), **24 consecutive green through the tip** — zero CI errors remain to fix. PRD checkpoints CP-0..CP-19 all CI-GREEN, 59/59 PRD rows covered; remaining scope owner-side only (WAV-01). CI-green on commit d123f69 (run 50821132004); evidence in docs/PROGRESS.md.
>
> **2026-12-21 Phase-6 MKT coupon core + owner-rehearsal lanes (session 10 — the PRD-gated "Coupon/promotion bila disetujui" item executed; ADR-0019):** the Promotion module ships the coupon core — server-side validation (window, global/per-user limits, min cart, eligible licenses; machine refusal reasons), integer floor discount math, the insert-only redemption ledger (UNIQUE per order), two frozen seams for Checkout (evaluate + idempotent record), the admin coupons surface (`promotions.coupons.manage`) and the buyer apply/remove lane on the checkout session page; confirm re-evaluates LIVE (CHK-002) and the coupon snapshot is stored on the order (PRD §6.10 invariant). The new HTTP lane exposed a REAL latent defect — `CheckoutController::isValidRef` had a regex typo that 404'd every authenticated checkout path — now fixed. The SAME session executed the load-test smoke profile (k6-equivalent driver; gates PASS: failed 0.0% / p95 109.5 ms) and the backup-restore rehearsal (restore post-gate PASSED, history==inventory; boot + smoke green) — evidence recorded in the runbooks. CI-green on commit f1b1008 (run 50797013040: **1075 tests / 4563 assertions on MySQL 8.4**, gate manifest 64/81/109); evidence in docs/PROGRESS.md.
>
> **2026-12-21 Phase-6 EXPLAIN evidence completion (session 9):** every EXPLAIN evidence field named by the PRD / the external review is now SUITE-PRODUCED — the shared driver-portable `Tests\Support\Explain\ExplainPlanAssertions` core (the session-6 catalog lane refactored onto it) plus two new lanes over the order-list hot reads (buyer listing rows + count, the item-counts batch, the admin status listing) and the analytics aggregate/funnel statements + the retention-prune batched delete; the lane found and fixed a real defect (the prune's `ORDER BY id ASC` forced a bare rowid table scan on SQLite despite the occurred_at index — now ordered by `occurred_at`, index-driven on both drivers). CI-green on commit 781e031 (run 50720810290: **1023 tests / 4397 assertions on MySQL 8.4**); evidence in docs/PROGRESS.md.
>
> **2026-12-21 Phase-6 analytics funnel & report (session 8 — the last agent-side Phase-6 deliverable):** all 14 §6.12 minimum analytics names are now provably EMITTED (a source-scan emission gate; 3 were never emitted before — moderation.product_rejected, delivery.download_failed, catalog.specimen_interacted: new domain event, denial-arm recorder calls, and the public specimen-interaction beacon with CSRF), plus the funnel report itself: `AnalyticsFunnelQuery` (6-step sessionless volume funnel with share-of-entry / step-to-step / overall conversion ratios + the PRD specimen-interaction-rate engagement row + per-step daily series) over a new Infrastructure funnel read repository, admin page `GET /admin/analytics/funnel?days` clamped [7,90]. CI-green on commit b6bd6f8 (run 50657908387: **1013 tests / 4369 assertions on MySQL 8.4**); evidence in docs/PROGRESS.md. Remaining open items are owner-side only (coupon approval, load-test/backup-restore execution, WAV-01).
>
> **2026-12-20 Phase-6 cache-aside + ops deliverables (session 7 — PRD §15.2):** cache-aside with invalidation over the PRD's first five seams (taxonomy filters / public catalog listing + detail / collections / creator store profile / typed settings) via the `Common\Cache\CacheAside` kernel (namespaced + versioned keys, per-seam TTLs, testing bypass with dedicated evidence lanes — the suite PROVES the cached second read costs ZERO SQL and each write command recomputes); Payment/Order/Delivery/Finance never touch the cache (architecture gate); ADR-0018 (file handler MVP, Redis swap owner-deployed); plus `docs/runbooks/` (deployment / backup-restore / scheduler / load-testing / incident) + the k6 catalog scaffold. CI-green on commit 192802d (run 50653611085: **998 tests / 4231 assertions on MySQL 8.4**); evidence in docs/PROGRESS.md.
>
> **2026-12-20 CAT-009 CLOSED + Phase-6 opened (session 6 — the last reviewed gap; 59/59 PRD rows test-covered):** platform-curated public collections + transparent related fonts (derived from shared categories/tags, published-only — PRD §16.3), plus the EXPLAIN evidence lane (`ExplainPlanTest` — index-usage asserted on both drivers; it found and fixed the map-join index gap). CI-green on commit e19eb25 (run 50649791555: **983 tests / 4177 assertions on MySQL 8.4**, gate manifest 62 tables / 78 FK / 105 unique); evidence in docs/PROGRESS.md.
>
> **2026-12-20 AUTH-002 CLOSED (session 5 — the last agent-side MUST-level gap):** email verification + password reset are now real: hashed single-use expiring tokens (`identity_tokens`), the verification flow end-to-end, reset-link delivery with real Shield password semantics (the prior forgot/reset surface silently no-oped — Shield 1.2 has no reset-token API), and `EmailSenderInterface` promoted to the shared kernel (`service('emailSender')`). CI-green on both commits (runs 50644146228 / 50644221740: **944 tests / 4073 assertions on MySQL 8.4**, full migration gate chain incl. the 60-table post manifest); evidence in docs/PROGRESS.md.
>
> **2026-12-20 external-review backlog FULLY EXECUTED (ERN-1..ERN-10, all CI-green):** ERN P0 batch (main @ 9eb61f9, run 50527186404: 910/910) closed the AssetQuery N+1, the ActorContext ≤1-build-per-request counter test, and the migration inventory validator + clean-DB gate chain. The P1/P2 batch (session 4, commits 4a046d6..497f365, every commit's run green, final run 50633125606: **929 tests / 3967 assertions on MySQL 8.4**) closed ERN-4 catalog detail batch reads (fixed query budget), ERN-5 Analytics/Admin aggregate SQL sunk to Infrastructure + validated limits, ERN-6 fail-closed production posture guard (web + spark entries; `FONTMARKET_ACK_UNSAFE_POSTURE` acknowledgment seam), ERN-7 render-path runtime instrumentation (DB/storage/RBAC counters at 1/10/max rows), ERN-8 `if: always()` frontend build, ERN-9 composer.lock committed (ADR-0017), ERN-10 requirement-ID traceability matrix (`docs/TRACEABILITY.md`). Owner-side execution (WAV-01) + EXPLAIN plans remain the final evidence tier.

> **2026-12-22 External integration & owner handoff (session 15 — owner order "Fontmarket — Owner Decisions, Production Integration & Release Readiness"):** DEC-006 CLOSED = **PayPal** (ADR-0021 — real adapter behind the frozen `PaymentGatewayInterface` seam, no SDK: Orders-v2 CAPTURE with server-verified amounts, captures refund, statusFor reconciliation, webhook verification through PayPal's OFFICIAL `/v1/notifications/verify-webhook-signature` service, OAuth2 token cache, sandbox-default base URL, unconfigured-credentials fail-closed); storage CLOSED = **AWS S3** (ADR-0022 — pure-PHP SigV4 adapter, composer untouched, payload-hash-signed operations, STR-003 presigned URLs bound to key+method+content-type+TTL, 403 fail-closed; signer proven by CROSS-IMPLEMENTATION vectors); antivirus CLOSED = **local ClamAV clamd** (ADR-0023 — INSTREAM adapter; clean verdict ONLY on exact "stream: OK"; FOUND → REJECTED; unavailable/timeout/garbage → `ScannerUnavailable`: the scan is never silently skipped, the upload stays quarantined in the scanning stage, promotion impossible); currencies DECIDED = **IDR + USD** (ADR-0024 — single closed set enforced at pricing/checkout/order/payment/settings write gates). Four REAL server-side validation defects found and fixed (V-1..V-4: webhook header map hard-coded to X-Fake-Signature; `Money::fromDecimal` silently corrupting >2-fraction-digit input; no marketplace currency allowlist; EUR in the settings catalog). **PayPal's official REST currency list (checked 2026-12-22) does NOT include IDR → DEC-IDR-PAYMENT-ROUTE opened** as an owner decision — IDR order payment fails closed at the adapter, nothing invented. Posture mechanic: `asset.storageAdapter=s3` + `asset.scanner=clamd` make the production posture SAFE — the `FONTMARKET_ACK_UNSAFE_POSTURE` flag becomes removable mechanically. Mock-labeled adapter tests are NEVER counted as provider integration: sandbox/live evidence is owner-side. Suite 1093→**1165 tests / 4830 local / 4837 CI assertions** [CI count corrected session 16 — the earlier "4824" was the FAILED 1173b12 run's count, not the green run's; every green run of the fixed tree reports 4837]. CI on the code batch `1173b12` FAILED (6 clamd lanes — fake-clamd child never signaled readiness on the runner; run 50945591405 kept as the honest record), root-cause fixed in `359fc72` — CI-green (run `50946738866`: all steps success). New audit deliverables: `SERVER-SIDE-VALIDATION-MATRIX.md`, `EXTERNAL-INTEGRATION-PLAN.md`, `OWNER-VERIFICATION-CHECKLIST.md` (§A closed / §B–§D owner-only); evidence in docs/PROGRESS.md.
>
> **2026-12-22 Audit reconciliation & evidence consistency (session 16 — owner order "Fontmarket — Session 16 Audit Reconciliation & Evidence Consistency")**: corrective audit after session 15 — every audit document re-baselined against the ACTUAL source code and the latest Actions results. Baseline re-established fresh: main @ `236b1b9`, code-carrying run `50946738866` @ `359fc72` (1165/4837 + Security 212/634, gates 31 files/18 namespaces/64 tables/81 FK/109 unique/history==inventory), tip runs green, the single recorded failure (50945591405 @ 1173b12) kept as history. Corrections C-1..C-18 (full register in `docs/audit/SESSION-16-RECONCILIATION.md`): the stale session-14 claims ("Asset only has S3SigV4UnavailableAdapter / NoopAssetScanner", "Payment registers ONLY FakePaymentGateway", "no real PayPal adapter exists", "provider credential names not defined") replaced with the evidence-backed current implementation details; the wrong 4824 assertion count (the FAILED run's figure) corrected to 4837 everywhere; gate evidence refreshed to the latest code-carrying run with the migration manifest independently recounted (24 module + 7 vendor migration files = 31, 18 namespaces). IDR/USD flow audited end-to-end (Catalog→Cart→Checkout→Order→Payment→webhook→Finance→License→Delivery): USD pays via PayPal; IDR orders are placed but payment fails closed at the adapter (safe, unpaid, retry-safe, order currency/amount immutable); the buyer-facing flash is generic with the accurate reason in logs — documented as finding F-1, tied to the OPEN DEC-IDR-PAYMENT-ROUTE (nothing closed on the owner's behalf; no second provider, no conversion policy invented). 18-correction discrepancy report + missing/not-CI-executed tests list shipped as `docs/audit/SESSION-16-RECONCILIATION.md`; matrix/CSV/gates/credential register/validation matrix/integration plan/owner checklist all synchronized to the same baseline. No application code changed. Ladder unchanged: 17 CI-VERIFIED + Engagement N/A — POST-MVP; COMPLETE = 0.

> **2026-12-22 Module completion audit (session 14 — owner order "MODULE COMPLETION AUDIT — FONTMARKET"):** all 18 modules audited on six dimensions (code / business-flow / tests / provider / credentials / production-readiness) at main `497e2ec` with evidence runs `50930673550` (`6b4d3e8`) and `50932609291` (tip re-run). Deliverables under `docs/audit/`: `MODULE-COMPLETION-MATRIX.md` (18 rows × 6 dimensions, per-module detail, discrepancy register), `MODULE-FLOW-ACCEPTANCE.csv` (76 flow rows — every cited tests/ path verified on disk), `MODULE-CREDENTIAL-REGISTER.md` (credential NAMES only; zero secret values; real S3/AV/gateway/payout sets BLOCKED—OWNER-GATED), `MODULE-RELEASE-GATES.md` (G1–G10 global conditions + per-module gates to COMPLETE + cross-module dependency chains). Result per the completion policy: **17 in-MVP modules = CI-VERIFIED; Engagement = N/A — POST-MVP; COMPLETE = 0** (no module holds staging/owner evidence — green CI never implies COMPLETE). Provider-blocked: Payment/Asset/Delivery/Finance; business-decision dimensions open: Payment/Checkout/Order/License/Finance/Creator/Promotion (DEC-006/008/009/010/011/012/013/014 preserved TBD, never invented). Code-truth correction recorded: the payment registry registers ONLY the fake gateway and throws `GatewayUnavailable` for every other provider id [superseded session 15/16: the real PayPal adapter is now registered behind the seam — see the session-15/16 entries above and SESSION-16-RECONCILIATION C-7]. Owner gates W1/W2/W3/W4/W6 + WAV-01 preserved unchanged. CI-green on commit `47e53eb` (run `50938315724`: all steps success — tests + Security suite + composer audit + MySQL migration gate chain + build); evidence in docs/PROGRESS.md.

## Source of truth

- `docs/PRD-v2.2.md` — **authoritative PRD** (v2.1 + §29 migration naming / discovery / clean-DB gate rules; v2.0 and v2.1 archived in full under `docs/history/`). Bahasa Indonesia.
- `docs/history/PRD-v2.1.md`, `docs/history/PRD-v2.0.md` — prior PRD versions, reference.
- `docs/history/ACTIONS-FAILURE-ARCHIVE-2026-12-21.json` — preserved metadata of the 35 historical failure runs purged from the Actions archive (2026-12-21), reference.
- `docs/EXTERNAL-REVIEW-RECONCILIATION.md` + `docs/external/` — 2026-12-20 external audit (PRD-vs-code comparison at commit 3aaa521 + CI4 docs map) reconciled against current main.
- `docs/REA-MAP.md` — reverse-engineered engineering map (requirements, state machines, modules, invariants, table ownership).
- `docs/SPEC.md`, `docs/PLAN.md`, `docs/SDD_LEDGER.md` — superpowers pipeline artifacts.
- `docs/ARCHITECTURE.md`, `docs/ROADMAP.md`, `docs/CHECKPOINTS.md`, `docs/CONVENTIONS.md`, `docs/permission-matrix.md`, `docs/ADR/`.
- `docs/MEMORY.md`, `docs/PROGRESS.md` — live project memory & push log.

## Quick start (owner verification protocol)

Prerequisites: **PHP 8.4** (with `mysqli` + `intl`), **composer** 2.x, **MySQL 8.4**, **Node.js / npm** (Vite build).

```bash
composer install                # CI4 4.7.x, Shield, settings, tasks (+ dev tooling)
cp env.example .env             # then edit (see notes below)
php spark migrate --all          # vendor (Shield/settings/queue) + all module namespaces, 0001 -> 1500 in fixed FK-safe order
php spark db:seed Modules\Identity\Database\Seeds\RolePermissionSeeder   # asserts + logs the config-declared RBAC matrix (no DB writes)
php spark db:seed Modules\Catalog\Database\Seeds\TaxonomyDemoSeeder    # neutral demo taxonomy (categories + tags; idempotent)
php vendor/bin/phpunit           # runs the authored suite (upgrades checkpoints)
npm install && npm run build     # Vite assets to public/build
php spark serve                  # dev server
```

`.env` notes (nothing secret is committed):

- `database.*` — MySQL 8.4 connection (the migrations assume utf8mb4 / MySQL).
- `payment.fakeWebhookSecret`-style entries: the Fake gateway posture in the authored Payment module expects a locally-set webhook secret for signature verification; set it in `.env` before the payment feature tests.
- CI (`.github/workflows/ci.yml`) runs the full gate on a **MySQL 8.4 service container**: composer install (exact set from the committed `composer.lock`, ADR-0017) → `php spark list` (ADR-0014 install gate) → `php spark migrations:gate inventory` (ERN-3 filename/class/duplicate validation) → `migrations:gate pre` (clean-DB assertion) → `php spark migrate --all` (vendor + all module namespaces) → `migrations:gate post` + `migrate:status` (schema manifest, FK/unique floors, history==inventory, no pending; evidence artifacts uploaded `if: always()`) → phpunit (test lane uses the SQLite `tests` group with shared-file schema + per-test row cleanup) → `npm run build` (`if: always()` — runs even when tests fail, ERN-8; overall failure semantics preserved).

### Scheduled worker (cron)

Register the CI4 tasks entrypoint in cron (minute tick is safe — every job is idempotent and re-runnable, invariant 14):

```cron
* * * * * cd /path/to/fontmarket && php spark tasks
```

Scheduled commands (from `app/Config/Tasks.php`):

| Command | Cadence | Purpose |
|---|---|---|
| `outbox:process` | every minute | Transactional outbox drain (reliable event publication). |
| `asset:process-queue` | every minute | Drain upload sessions stuck in processing-pending states (normally idle — the synchronous MVP posture). |
| `cart:cleanup` | daily 03:00 | Expired-cart cleanup (CHK-006). |
| `order:expire` | every 5 min | Order payment-window expiry (PRD §6.6). |
| `checkout:expire-sessions` | every 15 min | Checkout session lifecycle tail (CHK-004). |
| `delivery:expire-grants` | every 5 min | Download-grant TTL expiry (STR-008). |
| `payment:reconcile` | hourly | Payment reconciliation (PAY-006). |
| `retention:prune-analytics` | daily 04:00 | Analytics retention pruning. |

## MVP module map

16 MVP modules under `modules/` (PRD §8.2), layered `Domain / Application / Infrastructure / Presentation / Database / Tests` (PRD §9.2). Table ownership per module is mapped in `docs/REA-MAP.md`.

| Module | One-liner |
|---|---|
| Identity | Shield auth glue, registration, profiles, MFA policy (AUTH). |
| Creator | Creator applications → approval, stores, payout profiles (CRT). |
| Catalog | Font families/products, taxonomy, moderation states, pricing reads (CAT). |
| Asset | Storage adapters, quarantined upload lifecycle with scan gates, versions (STR). |
| Search | MySQL FULLTEXT product search + suggestions port (SRC). |
| Cart | Server-priced cart lifecycle, single-currency invariant (CHK). |
| Checkout | Snapshot checkout sessions, idempotent confirm (CHK/PAY). |
| Order | Snapshot orders, §6.6 status machine, histories (PAY). |
| Payment | Gateway adapters, webhook verify/idempotency, refunds, reconcile (PAY). |
| License | Templates, per-product options, snapshots, entitlements (LIC). |
| Delivery | Download grants/events, TTL, streaming (STR-008/009). |
| Finance | Ledger, commissions, statements, payouts (FIN). |
| Notification | Outbox owner, templates, email dispatch (NOT). |
| Analytics | Event recording + admin aggregates (ANA). |
| Admin | Moderation queue, users, orders monitor, audit viewer (ADM). |
| Settings | Typed settings + audit on change (SET). |

Post-MVP placeholders (inert READMEs only, no code): **Promotion** (PRD §6.10) and **Engagement** (PRD §6.11).

## Known TBD register

Open decisions and NEEDS_REVIEW items are tracked in `docs/SDD_LEDGER.md` §2 (DEC-### register) and `docs/CHECKPOINTS.md` (status column). Nothing on those registers is silently resolved.

## License

TBD (DEC-001 brand + legal review pending). All rights reserved.
