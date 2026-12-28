# MEMORY — Project Memory (agent + team)

Persistent memory of decisions, preferences, and working state. Append-only; newest at bottom.

## Session 2026-12-18 (kickoff)

- Client language: Bahasa Indonesia (conversation); repo docs/commits English (client choice, ADR-0015).
- Source of truth: PRD v2.0 **reinforced by v2.1** — both committed (`docs/PRD-v2.1.md`, `docs/history/PRD-v2.0.md`); v2.1 authoritative on conflict.
- Scope: entire MVP in one engagement; Promotion/Engagement = post-MVP inert stubs.
- Push: branch-per-module + PR, agent-merged as progress log (WAV-02).
- **Testing policy (WAV-01): author all code + tests; never execute tests in authoring env.** All checkpoints NEEDS_REVIEW.
- GitHub: repo `fontmarket`, owner `aqrorder-spec`, private; repo creation had to be done manually by client (plugin token lacks repo-create scope); agent pushes files/branches/PRs via plugin.
- Baselines: PHP 8.4, CI4 4.7.x, MySQL 8.4, CI4 views+Vite, queue database driver, Shield, local storage default (S3 adapter via SigV4), FULLTEXT search. TBD business items never invented (DEC register in SDD_LEDGER §2).
- Environment facts: authoring sandbox has git/node but NO PHP/Composer; vendor/ not committed; `docs/PLAN.md §4` = owner verification protocol.
- Client's standing meta-instructions for this project: (1) REA mapping first — done (`docs/REA-MAP.md`); (2) superpowers pipeline (spec+plan+SDD ledger) — done; (3) memory+progress tracking — this file + `docs/PROGRESS.md`; (4) frontend-design/VLM visual audit/scale-measurement/compare-to-reference — **deferred**: no runnable frontend in authoring env; apply when owner boots the app (no reference image supplied either).
- Open blockers: none. Repo created manually by client on 2026-12-18 (aqrorder-spec/fontmarket, private); agent push/PR scopes work; repo-create scope absent from token (manual step only).

## Session 2026-12-18 (later): appstarter reference upload

- Client uploaded `zai-fontmarket.zip` = stock `codeigniter4/appstarter` **with vendor/ and composer.lock (codeigniter4/framework v4.7.7, phpunit 10.5.67, php ^8.2)**. Extracted at `/home/z/my-project/fontmarket-upstream/zai-fontmarket/`.
- Used as: (a) the real skeleton base for the platform branch (stock configs copied verbatim; custom configs re-authored against exact stock shapes — fixed API drift in Filters [CorsFilter→Cors, perfmetrics→performance, required filters kept], Autoload [extends AutoloadConfig], Paths [string props], Boot [procedural], Session/Cache/Email props, phpunit bootstrap path), and (b) a **read-only API reference** for module authoring (subagents may verify framework class/method signatures in `.../vendor/codeigniter4/framework/system/`).
- vendor/ + stock composer.lock are NOT committed (repo adds shield/queue/tasks/settings to require → lock regenerates at owner install; phpunit pinned ^10.5.16 to match the framework era).
- Discovery strategy (final): `Config\Modules::$enabled = true` with aliases `events, registrars, services` (package self-registration for Shield/settings/queue/tasks); **`routes` alias removed** — module routes are required explicitly by app/Config/Routes.php; Shield auth routes registered by the Identity module (Shield does not auto-register routes).
- Stock example tests (HealthTest, ExampleDatabaseTest, ExampleSessionTest) kept as owner sanity probes; single phpunit suite runs `./tests`.

## Session 2026-12-18 (push phase): channel constraint discovered

- **Subagents have NO GitHub MCP tool access** (verified: 3 parallel publish subagents all blocked). Only the main agent's MCP channel can push. => All file content must flow through the main agent's push_files calls; subagents remain useful for local authoring only.
- **Single-file size cap:** PRD markdown (~93KB / 1850 lines) exceeds the single-call push channel (Read output persisted/truncated at ~100KB; emit limits risk truncation mid-JSON). Decision: PRD text import deferred — next session does chunked reads (4×~460 lines) then one push, or the owner drags the two .md files into the GitHub web UI (paths: docs/PRD-v2.1.md, docs/history/PRD-v2.0.md). Local copies remain source of truth at `/home/z/my-project/fontmarket/docs/`.
- Resume protocol for every session: read this file + `docs/PROGRESS.md`; local tree `/home/z/my-project/fontmarket/` is authoritative; push remaining items per PROGRESS rows; keep PR-per-module pattern; update this file at session end.

## Session 2026-12-18 (session end): write-channel loss + resume point

- **GitHub App write access to `aqrorder-spec/fontmarket` was lost mid-session** after 5 successful skeleton commits (last OK: 919c311 "contracts + null fallbacks"). Symptom: `POST /git/trees` → 403 "Resource not accessible by integration"; READS still work (list_commits OK). Per plugin guidance: do NOT retry blindly.
- **USER ACTION REQUIRED:** GitHub → Settings → Applications → (the GitHub app this chat uses) → Repository access → add `aqrorder-spec/fontmarket` to the authorized scope (or All repositories), then resume the session.
- Progress solid: PR #1 (foundation docs, 27 files) MERGED to main (bf57d6a). Skeleton branch has 5 commits: cf0f9ec tooling, 68cf070 custom configs (13), d30d119 kernel (19), 919c311 contracts (4).
- Skeleton remaining files to push (read fresh from local tree before emitting): spark, preload.php, .github/workflows/ci.yml, .gitignore (updated stock+extras version), public/{index.php, robots.txt, .htaccess}, app/{Common.php, .htaccess, index.html, Controllers/{BaseController,Home}.php, Language/en/Validation.php, placeholder .gitkeeps, Database .gitkeeps}, app/Config/{Paths.php + Boot/{development,production,testing}.php + 38 stock configs}, app/Views/{layouts/public.php, storefront/pages/404.php, welcome_message.php, errors/**(11)}, resources/{css/app.css, js/app.js, js/specimen.js}, tests/{custom: _support/TestCase.php, architecture/NoSideEffectsInViewTest.php, unit/Common/{AuthorizerTest,MoneyTest,TransitionGuardTest}.php; stock: unit/HealthTest.php, database/ExampleDatabaseTest.php, session/ExampleSessionTest.php, _support/{ConfigReader,ExampleModel,example migration+seeder}, index.html, README.md, .htaccess}, writable/{.htaccess + 6 index.html}.
- LESSON: the failed 6th emission had a transcription typo (duplicated phrase in app/Common.php content) — ALWAYS Read the file fresh immediately before emitting into push_files; never emit from stale memory of content.
- Then: create PR #2 (feature/platform-skeleton → main) + merge; next: PRD imports (row 0b) via chunked reads; then modules 3–18 per PLAN §0 (Identity → Creator → License(5th!) → Catalog → Asset → Search → Cart → Order(10th) → Checkout → Payment → Delivery → Finance → Notification → Analytics → Admin → Settings), authored by subagents LOCALLY (they have no MCP access — verified), pushed by main agent only; each module branch + PR + merge; PROGRESS row per module.

## Session 2026-12-18 (resume, write channel still blocked): local authoring wave 1

- Resume attempt: GitHub App write access STILL denied (`POST /git/trees` → 403 "Resource not accessible by integration"; reads OK). User told to re-authorize: GitHub → Settings → Applications → the chat GitHub App → Repository access → add `aqrorder-spec/fontmarket`, then resume. NOT retried blindly (plugin guidance).
- Meanwhile 3 parallel subagents authored wave-1 modules locally (verification done: strict_types everywhere, file trees complete, cross-module event contract matches):
  - **Identity** (23 files): Shield seam isolated in `Infrastructure/ShieldUserRepository` (NEEDS_REVIEW items for Shield 1.2 API drift, ADR-0014 gate); MfaPolicy seam (AUTH-006, no mechanism invented); subscribes `creator.application_approved` → `GrantCreatorGroup`.
  - **Creator** (37 files): application state machine via TransitionGuard (fallback machine, PRD §6.2 silent), 4-table migration 2026-12-18-0100, payout fields encrypted via `service('encrypter')`, IDOR ownership checks; emits `CreatorApproved` (payload user_id+application_id).
  - **License part 1** (18 files): license_templates only (LIC-001), migration 2026-12-18-0140, `LicenseOptionQueryInterface` frozen seam for Catalog part 2, DEC-013 discipline (no seeds, no invented terms); admin CRUD gated by ADMIN_SETTINGS_MANAGE (recorded-decision comment).
  - Views: app/Views/{auth,account,creator,admin,storefront/creator_store} + `layouts/admin.php` (created by Creator agent; License reuses). Tests under tests/{unit,integration,feature}/Modules/<Name>/ (authored, NOT executed, WAV-01).
- **Kernel defects found by agents + fixed locally (pending push to feature/platform-skeleton):**
  1. `ActorContextFactory` called `auth_groups()` — helper defined nowhere (Shield 1.2 has none) → replaced with `config(\Config\AuthGroups::class)`.
  2. Module migrations invisible to `spark migrate --all` with the single `Modules\` prefix (verified: MigrationRunner L447 iterates autoloader prefixes) → added 16 per-module PSR-4 prefixes in `app/Config/Autoload.php`.
  3. Local tree had LOST `app/Common/Contracts/AuditWriterInterface.php` (exists on remote, 827B) → local restored byte-identical to remote.
  4. `layouts/public.php` linked GET /logout but Identity routes POST /logout → layout now uses a CSRF POST form.
- Push queue once write access returns (order): remaining 86 skeleton files (PROGRESS row 2 list) + 4 kernel-fix updates (ActorContextFactory, Autoload.php, layouts/public.php + verify .gitignore/README unchanged) → PR #2 + merge → PRD import row 0b (chunked-read strategy, then one push per file) → module branches `feature/{identity,creator,license}` (files now on disk) as PRs #3-#5 → continue authoring wave 2 (Catalog incl. License part 2, Asset, Search).
- Authoring order note: Catalog must include License part 2 (`product_license_options` migration 2026-12-18-0220) per PLAN §3.

## Session 2026-12-18 (resume 2: git-bash channel test + gap re-verification)

- User asked: try pushing via git bash + superpowers git skill. **Result: git bash = READ ONLY.** The repo is (now) PUBLIC (`api.github.com/repos/aqrorder-spec/fontmarket` → `"private": false`) — unauthenticated `git ls-remote`/`fetch` work; `git push` fails (`fatal: could not read Username`, no PAT/SSH/gh/credential-helper in sandbox). Flagged to user: if repo should be private, flip it in repo Settings. Policy forbids storing user tokens, so git-bash push stays dead; MCP push_files/create_or_update_file remain the ONLY write channel.
- **403 still present on MCP writes** (`POST /git/trees` → "Resource not accessible by integration"; Batch A attempt with ci.yml + 8 .gitkeeps + 3 configs failed). Per plugin guidance: no blind retry. USER ACTION (only blocker): GitHub → Settings → Applications → Installed GitHub Apps → this chat's app → Repository access → add `aqrorder-spec/fontmarket` (or All repositories).
- **Remote is FURTHER than MEMORY last recorded:** feature/platform-skeleton now has 11+ commits, 93 files @ feae1db — spark/preload/front controller (f7197c9), Paths+app controllers+writable guards (ce9fac1), language+tests guards (4cb8451), test support base (6c3c935), example fixtures (53e4b53), kernel test suite (a68bb59), kernel unit tests (257c3a7), CLI+production error views (77a500f), HTML error views 400+404 (feae1db). `.probe` already removed (830da2d). Remote branches: main (bf57d6a), docs/foundation (41240fb), feature/platform-skeleton (feae1db). No module branches yet.
- **Exact gap (verified via fetch + blob-hash diff, `scripts/remote_diff.py`):** local 275 files vs remote 93 → **182 missing + 22 trivial diffs** (Autoload/others = whitespace-only alignment; substantive only: .gitignore local +113 lines fuller, Auth.php +2 lines, Constants.php +1, TransitionGuard.php +1, Boot/development.php +1). docs/** (33 of the 182) are already on main via PR #1 — NOT needed on skeleton branch. Real remaining skeleton writes ≈ 149 files + ~6 updates. Full measured batch plan with byte sizes + commit messages: **`/home/z/my-project/scripts/push_queue.json`** (~12KB/batch bin-packing; 3 files >12KB via contents API: Mimes 15.7KB, error_exception 17KB, welcome_message 17.4KB).
- Local tree snapshotted to git branch `workspace` (fdc91b2) inside /home/z/my-project/fontmarket/.git — future sessions: `git fetch origin && python3 scripts/remote_diff.py origin/feature/platform-skeleton` to re-verify gap in seconds.
- LESSON (repeat): bash `cat` can mangle `[main]` as `ain]` in terminal display — the Read tool is authoritative for content; always re-Read before emit.

## Conventions agreed (see docs/CONVENTIONS.md)

- Namespaces `Modules\<Name>\...`; tables snake_case; FK `<table>_id`; enums string-backed; money int minor units; slugs unique-scoped; migrations `YYYY-MM-DD-HHMMSS_Name.php` with fixed prefixes (PLAN §3).
- Views: app/Views/{storefront,account,creator,admin}; ViewModel-only; no queries/storage/network in views (guardrail tests).

## Session 2026-12-18 (resume 3): standing rule — task-complete → memory update + git push

- **USER standing rule (verbatim intent): "update memory setiap task selesai push git dengan git bash skills superpowers"** — after EVERY completed task: (1) update docs/MEMORY.md + docs/PROGRESS.md (+ scripts/push_queue.json) immediately, (2) push to GitHub, (3) run via superpowers pipeline. Channel reality (unchanged): git bash has NO credentials in sandbox (policy forbids storing user tokens) → git bash role = local snapshot commits (workspace branch) + fetch/diff verification; GitHub MCP push_files/create_or_update_file = ONLY remote write channel. Rule operationalized: batch/module/PR completed → memory+progress updated → local git commit → MCP push → verify → record.
- Session start state re-verified: origin fetched; feature/platform-skeleton @ feae1db (93 files), main @ bf57d6a, gap = 182 + 22 (204 writes) per scripts/remote_diff.py.
- Batch A retry this session (ci.yml + 8 .gitkeeps + ForeignCharacters/Images/Publisher, ~3.8KB): **STILL 403 "Resource not accessible by integration"** on POST /git/trees. Plugin guidance: no same-param retry. The ONLY blocker remains: GitHub App (this chat's GitHub plugin) has not been granted repo access to aqrorder-spec/fontmarket. User fix path (2 min): GitHub → Settings → Applications → Installed GitHub Apps → [the app] → Configure → Repository access → "Only select repositories" → add `aqrorder-spec/fontmarket` (or "All repositories") → Save.
- Standing rule operational even while blocked: memory + progress + queue updates are still committed locally via git bash on `workspace` branch each session/task.

## Session 2026-12-18 (resume 4): PAT channel — ALL WORK PUSHED TO main

- **User supplied a fine-grained PAT (env-only; never written to any file — policy).** Channel saga, empirically mapped: (1) git HTTPS transport REJECTS this PAT ("Invalid username or token") even though REST accepts it — git-bash push stays dead; (2) REST git-data API works: blobs/commits/refs/trees OK, **but** POST /git/trees with `base_tree` → 403 "Resource not accessible by personal access token" (fine-grained PAT limitation) → workaround = full-entry tree POSTs (all entries, no base_tree) + upfront blob uploads; (3) tree entries touching `.github/workflows/**` → 403 (token lacks **Workflows** permission — standard GitHub protection); (4) POST /pulls → 403 (token lacks **Pull requests** permission) → merges done as DIRECT two-parent merge commits on main via git refs API (contents:write works).
- **PUSHED (verified: main @ d9db63b160 = 510 files, local==remote minus ci.yml, zero diffs):** 7-branch stack feature/{platform-skeleton→identity→creator→license→catalog→asset→search} each 1 commit + 1 direct merge commit into main (WAV-02 branch-per-module discipline kept; PR ceremony replaced by merge commits — recorded deviation). Docs commit carried PROGRESS/MEMORY records + **PRD imports (row 0b DONE: docs/PRD-v2.1.md + docs/history/)**.
- **Wave-2 modules authored this session** (3 parallel subagents; 2 hit subagent limits AFTER writing complete trees to disk — verified structurally: strict_types 173/173, presentation/domain/infra/tests/views complete): Catalog (CAT-001..009 + product_license_options 0220), Asset (STR-001..009, 0300), Search (SRC-001..005, no tables). **Cross-module reconciliation done by main agent:** Search projection realigned to Catalog's ACTUAL schema (font_families/font_metadata joins, price_amount_minor, FULLTEXT (display_name, short_description, full_description), font_styles keyed by font_family_id, family-identity LIKE branch for SRC-001 creator/foundry matching, dropped unsubscribed catalog.product_archived, test stand-ins + fakes + unit assertions updated).
- **OWNER-PENDING (2):** (a) `.github/workflows/ci.yml` not on remote — push via web UI or a PAT with Workflows permission (file is in local tree + skeleton branch locally); (b) pull-requests permission on the PAT if PR-based flow wanted for future modules — otherwise direct merge commits continue.
- Tooling (local, reusable): scripts/build_branches.sh (surgical WAV-02 branch stack from workspace tree), scripts/push_rest.py (REST blob/tree/commit/ref pipeline, blob cache scripts/.blob_cache.json, idempotent), scripts/merge_main.py (direct merges + docs commit + final local-vs-remote verification).
- Token discipline: PAT lives ONLY in the bash session env per invocation; never in any file, repo, or log. Session shell resets between calls — re-export per command.

## Session 2026-12-18 (resume 5): wave 3 authored — Cart, Order, License part 3 (all local; push channel absent this session)

- Session reality: previous session's PAT is NOT available (env-only, per-invocation; shell resets). MCP write channel untested this session (last known 403). Local authoring + workspace-branch commits proceed regardless; pushes queue up for a future credentialed session (PROGRESS rows 9/10/10b "pending").
- **NEW PROCESS STEP (improvement over wave 2's post-hoc reconciliation): the main agent PRE-FREEZES cross-module seams BEFORE launching parallel subagents.** For wave 3 the main agent authored `modules/Order/Application/Contracts/{PlaceOrderInterface, OrderQueryInterface, OrderSnapshotQueryInterface, OrderStatusMutationInterface}` + 6 DTOs (PlaceOrderRequest/PlaceOrderItemRequest/OrderCreationResult/OrderSummary/OrderDetail/OrderWithItems); 7-b implemented them verbatim (16/16 methods byte-verified); 7-c consumed them — zero cross-module drift this wave (vs wave 2's Search↔Catalog repair).
- Wave-3 authored (all strict_types verified 46/46, 63/63, 64/64; FK order 0500→0700→0900 correct): Cart (28 files: no price columns anywhere, single-currency guard, IDOR-safe item ops, cart:cleanup TTL TBD 30d, CartProductProjection = documented read-only projection over products (Search precedent; single reconciliation point, RECONCILED against 0200 columns)); Order (47 files: OrderStatus MAP + 10 events order.*, opaque order_number FM-+22 base62, UNIQUE idempotency_key replay, order:expire everyFiveMinutes added to app/Config/Tasks.php by main agent (NEEDS_REVIEW everyFiveMinutes vs cron fallback), ownership enforced inside PlaceOrder via service('actorContext')); License part 3 (46 files: entitlements UNIQUE(order_item_id) idempotent issuance on 'order.paid' subscription, markFulfilled post-commit, active↔revoked only, receipt sha256 verification hash, template_version NULL-able because 0140 has NO version column — main agent's prompt assumption corrected by subagent against real schema).
- License command renamed by main agent: `license:issue-entitlements` (was `issue-entitlements`; convention cart:/order: consistency).
- NEEDS_REVIEW carried forward: Catalog's ProductPricingQuery implementation leaves templateName NULL (Cart worked around via License licenseOptionQuery); app/Config/Tasks.php references `asset:process-queue` command that Asset never authored (Asset processes via queue jobs; resolve in wave 6 integration).
- Next: wave 4 (Checkout, Payment, Delivery) — Payment seams pre-frozen by main agent BEFORE launch (InitiatePaymentInterface, PaymentStatusQueryInterface + 3 DTOs; see wave-4 memory entry).

## Session 2026-12-18 (resume 5, cont.): wave 4 authored — Checkout, Payment, Delivery (all local)

- Payment seams pre-frozen by main agent before launch (5 files: InitiatePaymentInterface + PaymentStatusQueryInterface + InitiatePaymentRequest/PaymentInstruction/PaymentStatusView DTOs) — 8-b implemented verbatim; 8-a consumed via guarded PaymentProvider (parallel-wave safety, OrderSnapshotProvider pattern). Cross-wire verified by main agent: Checkout→`\Modules\Payment\Config\Services::initiatePayment()/paymentStatusQuery()` names match Payment's registered static accessors exactly.
- Authored: Checkout (48 files: 0600 checkout_sessions with UNIQUE idempotency_key; live revalidation at confirm — order snapshot uses CURRENT prices, never initiation-time cart prices; CHK-005 guest TBD → authenticated-only; CheckoutProductProjection = Cart precedent over products+creator_stores; order_id logical ref only (0600 lands before 0700 — no physical FK, NEEDS_REVIEW recorded)); Payment (87 files: 0800 4 tables; PaymentGatewayInterface + FakePaymentGateway default (X-Fake-Signature HMAC-sha256 via hash_equals, secret env `payment.fakeWebhookSecret`); webhook POST /webhooks/payments/{provider} (csrf-exempt via global except webhooks/*); idempotency anchored on UNIQUE(provider_event_id); sandbox routes GET/POST /webhooks/fake/* marked SANDBOX/NEEDS_REVIEW); Delivery (46 files: 1000 download_grants/download_events; implements Asset's EntitlementQueryInterface seam via rebind `Asset\Services::bind(...)` from its register(); stream route account/downloads/{entitlementId}/latest (proxied posture); presigned URLs never logged/audited).
- Subagent failure mode NEW this wave: 8-c first run exceeded max turns BEFORE writing ANY file (over-reading). Retry with hardened efficiency rules (≤25 reads, write immediately) succeeded in one pass — pattern recorded for future waves: ALWAYS include hard read-budget + "write immediately" instructions.
- app/Config/Tasks.php updated by main agent: + checkout:expire-sessions (everyFifteenMinutes), + delivery:expire-grants (every 5 min), + payment:reconcile (hourly). everyFiveMinutes/everyFifteenMinutes marked NEEDS_REVIEW vs cron() fallback (ADR-0014).
- Cross-module state flow now complete: Cart→Checkout(live revalidate+price)→Order(place snapshot)→Payment(initiate/verify/markPaid)→Order(paid)→[outbox order.paid]→License(entitlements+markFulfilled)→Delivery(authorizeDownload via rebind+grants). All events order.*/payment.*/license.*/delivery.*/checkout.* flow through the outbox seam (NullOutbox until Notification wave 5).
- Next: wave 5 (Finance, Notification, Analytics) — Notification owns outbox_events + OutboxInterface implementation (the drain `outbox:process` Tasks.php line expects); Analytics owns analytics_events + retention:prune-analytics command.

## Session 2026-12-18 (resume 5, cont. 2): wave 5 authored — Finance, Notification, Analytics (all local)

- Authored: Finance (91 files: 1100 migration 8 tables; ledger append-only with NO update/delete repo methods; commission_rules ships EMPTY (DEC-010, default 0 bps snapshot); subscribes order.paid→RecordOrderSettlement + finance.refund_processed→RecordRefundAdjustment; payout workflow requested→approved→processed with PayoutExceedsPayable invariant 10; creator sales + admin finance views/routes), Notification (45 files: 1200 outbox_events/notification_templates/notification_attempts; DatabaseOutbox implements Common\Contracts\OutboxInterface via shared db() insert joining caller's transaction; OutboxProcessor drain `outbox:process` (Tasks.php everyMinute line matches EXACTLY) with attempts/backoff 2^n/max 5/lease 300s; ReplayedDomainEvent preserves subscriber name contract; event→template MAP 8 entries, templates ship EMPTY with neutral fallback (DEC-013 spirit); queue-backed dispatch = NEEDS_REVIEW documented deviation, no queue API guessed), Analytics (28 files: 1300 analytics_events; wildcard subscribeToAll recorder with NAME_MAP (delivery.download_completed→delivery.download_succeeded etc.) + PII scrubber; retention:prune-analytics command name byte-matches Tasks.php; NOT_DERIVABLE gap list documented for wave-6: catalog.product_viewed, catalog.specimen_interacted, cart.item_added, moderation.product_rejected, delivery.download_failed).
- MAIN AGENT KERNEL WIRING DONE: app/Config/Services::outbox() now resolves \Modules\Notification\Config\Services::databaseOutbox() (class_exists+method_exists guard, NullOutbox fallback). auditWriter() still NullAuditWriter → Admin (wave 6) rewires it the same way.
- Outbox is now LIVE across the codebase: every module's service('outbox')->append() writes outbox_events rows inside its transaction; the scheduled drain dispatches post-commit; Notification sends emails; Analytics records; License issues entitlements; Finance records ledger entries. (Execution verification = owner env per WAV-01.)
- Remaining: wave 6 (Admin = audit_logs + real AuditWriter + dashboard/user monitors; Settings = codeigniter4/settings typed service + Marketplace.* TBD defaults + admin UI; Integration = seeds + Shield group/permission seed data + Promotion/Engagement stubs + README final + CHECKPOINTS final + Tasks.php reconcile + small cross-module fixes: Catalog ProductPricingQuery templateName NULL, analytics read-path wiring, checkout_sessions.order_id FK follow-up migration).

## Session 2026-12-18 (resume 5, final): wave 6 authored — PRD authoring COMPLETE

- Wave 6: Admin (33 files: 1500 audit_logs append-only, no update/delete repo methods, context scrubber; DatabaseAuditWriter = real AuditWriterInterface impl via shared db(); dashboard per-tile permission gating via capabilityFlags; users monitor = documented read-only projection over Shield users), Settings (19 files: SettingsCatalog registry for the 7 PRD §13.2 Marketplace.* keys with TBD defaults; typed SettingsService with per-key validation + audit-with-reason on update; SettingStoreInterface = VendorSettingStore (function_exists('setting') guard, ADR-0014 NEEDS_REVIEW) + ArraySettingStore fallback; NO own migration — vendor package owns the settings table), Integration final (RolePermissionSeeder zero-write assert + TaxonomyDemoSeeder 8 neutral rows; Promotion/Engagement README-only stubs; README full rewrite w/ owner protocol + 8-command scheduler table; CHECKPOINTS CP-18 + complete line; asset:process-queue command authored with read-only projection + per-row synthetic actor (Tasks.php line now consistent — byte-match verified); migration 1400 adds checkout_sessions→orders FK (MySQLi-guarded raw ALTER, SQLite lane safe); Catalog ProductPricingQuery template_name now resolved via License seam (both call sites, RECONCILED tag — closes the wave-3 flag); analytics read-path wired: catalog.product_viewed in PublicCatalogController + cart.item_added in AddItemToCart (best-effort try/Throwable)).
- MAIN AGENT FINAL KERNEL WIRING: app/Config/Services::auditWriter() → Modules\Admin\Config\Services::auditWriter() (guarded, NullAuditWriter fallback). Both kernel contracts (outbox + audit) now resolve module implementations.
- FINAL STATE: 18 module dirs (16 MVP + 2 inert stubs), 17 migrations 0001→1500, 16 module route files (aggregator + Autoload + registerModules lists all pre-wired since the skeleton — zero shared-config edits needed by modules), 650 module/kernel PHP files 100% strict_types (2 stock appstarter controllers intentionally verbatim per ADR-0016), full commerce flow authored end-to-end: Cart→Checkout(revalidate+price)→Order(snapshot)→Payment(fake gateway+webhook idempotent)→order.paid→[outbox drain]→License(entitlements+markFulfilled)→Delivery(authorize+grant+stream)→Finance(ledger+payout) with Notification(emails) + Analytics(events) + Admin(audit+dashboards) + Settings(typed keys).
- PUSH STATE: rows 9–19 (waves 3–6, ~480 new files + edits) authored locally on workspace branch (commits 1eaf201, 3f77aef, 7eedfa2 + wave-6 commit); remote main @ ba033b7 lacks them. Channel still absent this session (no PAT; MCP write last known 403 — single probe to be made at session end, result recorded below). NEXT SESSION resume: probe channel → if alive, push via build_branches.sh + push_rest.py + merge_main.py (feature branches cart/order/license-p3/checkout/payment/delivery/finance/notification/analytics/admin/settings + docs commit) → verify zero-diff.
- Owner handoff (README): composer install → migrate --all (0001→1500) → 2 seeders → phpunit → npm build → spark serve → cron spark tasks. All checkpoints NEEDS_REVIEW until then (WAV-01).

## Session 2026-12-18 (resume 6): PAT git-HTTPS channel — waves 3–6 PUSHED (551 writes)

- User supplied a NEW fine-grained PAT (env-only per invocation; never written to any file). This one authenticates over git HTTPS transport (unlike resume-4's REST-only PAT): `git ls-remote` + `git push` both work. Fastest channel to date — one git push replaced the whole queued REST batch plan.
- Reusable method: staging repo `/tmp/fm-push` based on remote main (fetch refs/remotes/origin/main from the workspace repo), populate via `git archive HEAD fontmarket | tar -x --strip-components=1` (exact tracked project tree, junk excluded), normalize modes 644 (workspace snapshot recorded 755 on ALL files — 504 mode-only diff noise; spark 755 per stock appstarter), verify delta (`scripts/verify_push_delta.py`: A / M-content / M-mode), commit, `git push <PAT-URL> HEAD:main`.
- **PUSHED (fast-forward, no force): main ba033b7 → b988c52 = 551 files changed, 540 new + 11 updates** (README.md, app/Config/{Services,Tasks}.php, docs/{CHECKPOINTS,MEMORY,PROGRESS}.md, Catalog {ProductPricingQuery,PublicCatalogController} template_name fix + analytics wiring, License {Routes,Services,DatabaseProvider} p3). Remote main = 1049 files = full local tree (1050) minus ci.yml.
- ci.yml attempt REJECTED: "refusing to allow a Personal Access Token to create or update workflow ... without `workflow` scope" — **OWNER-PENDING unchanged** (PAT with Workflows permission or web-UI add; file safe in local tree + workspace repo).
- Probe branch `probe/write-channel-2026-12-18` deleted (cleanup; it had verified the MCP write channel — MCP pushing now redundant given the PAT git channel).
- WAV-02 deviation (recorded): rows 9–19 landed as ONE commit per user directive "push cepat" (fast push), not per-module branches; PR ceremony had already been replaced by direct merges since resume-4. Branch-per-module discipline resumes only if a future PR-based flow is wanted (needs PAT with pull-requests scope).
- Next: owner execution protocol only (README: composer install → migrate --all 0001→1500 → seeders → phpunit → npm build → spark serve → cron spark tasks); all checkpoints NEEDS_REVIEW (WAV-01) until then.

## Session 2026-12-18 (resume 7): ci.yml retries — channel matrix exhausted, owner-pending unchanged

- User: "coba push" (x2 after resume-6). ci.yml retried 3x via PAT git push from /tmp/fm-push (staging commit 53945ed on top of 641f4d0) — all rejected: "refusing to allow a Personal Access Token to create or update workflow `.github/workflows/ci.yml` without `workflow` scope". PAT itself remains VALID (ls-remote authenticates; contents write proven by b988c52).
- MCP write channel re-tested 2x: `create_or_update_file` (PUT /contents) → 403 "Resource not accessible by integration"; `push_files` (POST /git/trees) → 403 same. GitHub App cannot write this repo (repo not in app's authorized scope per MCP tool guidance; user must add repo in Settings → Applications if MCP route wanted).
- Channel matrix for ci.yml now complete: PAT-git = workflow-scope blocked; PAT-REST = 403 (resume-4); MCP-app = 403 (integration). Sole path = owner action: (a) edit fine-grained PAT → Permissions → Workflows: Read and write (token string unchanged → retry push passes; rebuild staging if /tmp recycled: copy fontmarket/.github/workflows/ci.yml, commit, push), or (b) web-UI paste.
- Zero-diff re-verified post-retries: remote main 641f4d0 = 1049 files, zero content-diff vs local tree (1050 files); sole gap = .github/workflows/ci.yml. Probe branches confirmed deleted (remote heads: docs/*, feature/*, main only). WAV-02 note: 53945ed uses same single-commit convention per user "push cepat" directive.

## Session 2026-12-18 (resume 8): ci.yml PUSHED — 1050/1050 full parity, push phase CLOSED

- Root cause of every prior ci.yml rejection identified and bypassed: **fine-grained PATs are structurally barred from writing `.github/workflows/**` (no permission can enable it); only a CLASSIC PAT with the `workflow` scope can.** Guided the user through token creation (scopes `repo` + `workflow`); user pasted a classic token (`ghp_…`, env-only per invocation; never written to any file).
- ci.yml landed: staging /tmp/fm-push still held prepared commit 53945ed → mode normalized 755→644 (amended to 7b2581c) → `git push` fast-forward **641f4d0..7b2581c** (no force). Blob 41dad48f identical local↔remote.
- **VERIFIED (`scripts/verify_zero_diff.py 7b2581c`): local 1050 = remote 1050, 0 missing / 0 extra / 0 content diffs (after the docs-sync commit below). Owner-pending ci.yml item CLOSED — no push work remains anywhere in the project.**
- Docs sync commit: PROGRESS row 2 closed + footer parity statement + MEMORY resume-8 record + verify_zero_diff.py default sha bumped to 7b2581c.
- Channel knowledge consolidated (final): classic PAT repo+workflow = the only token type that can push workflow files; fine-grained PAT = structurally barred (regardless of permissions); GitHub App MCP = repo outside app authorization scope (403). All future pushes can use any valid classic PAT with repo scope; workflows additionally need workflow scope.
- Next-session resume point: NOTHING left to push. Owner execution protocol only (README): composer install → spark migrate --all (0001→1500) → 2 seeders → phpunit → npm build → spark serve → cron spark tasks. All checkpoints NEEDS_REVIEW (WAV-01) until then. Deferred client meta-instructions (frontend-design/VLM visual audit/scale-measurement/compare-to-reference) apply once the app boots in the owner env.

## Session 2026-12-18 (resume 8, cont.): CI audit — workflow YAML parse bug fixed

- User: "audit issue ci action fail". Both CI runs (7b2581c, 52a7edb) had failed INSTANTLY with **0 jobs created, 0 logs, 0 check runs** (created_at == updated_at; run name rendered as the file path). Diagnosis: GitHub never parsed the workflow at all.
- **Root cause: `.github/workflows/ci.yml` line 65 col 45 — unquoted colon+space inside a step name (`... (all namespaces: modules + ...)`) → invalid YAML ("mapping values are not allowed here").** Confirmed by local `yaml.safe_load` failing at the exact same line/column. No CI step (composer/phpunit/npm) ever executed — the failure was 100% authoring-time YAML, not code/tests.
- Fix: step renamed to `"Run migrations --all (modules + Shield/Settings/Queue)"` (quoted, colon removed); YAML re-validated locally (10 steps parse). LESSON: validate every future workflow with `python3 -c yaml.safe_load` BEFORE pushing; never leave a `: ` inside unquoted YAML scalar values (step names, etc.).
- Fix commit pushed with this MEMORY note; new CI run triggered by the fixed file. Follow-up: any FURTHER CI failures are now real runtime/test issues (composer resolution, migration chain, phpunit suite — all authored-never-executed per WAV-01); audit them separately when they surface.
- **Audit wave 2 (run 50244249026, same session): composer install PASSED (71 pkgs, framework v4.7.7 = reference lock) → real failure at step 8 `php spark list`: `Undefined constant "CodeIgniter\Config\SUPPORTPATH"` (AutoloadConfig.php:147).** Root cause chain (verified against stock vendor from re-extracted upload zip): AutoloadConfig::__construct touches SUPPORTPATH ONLY when `$_SERVER['CI_ENVIRONMENT'] === 'testing'`; SUPPORTPATH is defined ONLY by `system/Test/bootstrap.php` (phpunit lane) and `system/util_bootstrap.php` (non-spark CLI lane) — the **spark boot lane NEVER defines it → `spark` + testing env = fatal even on stock appstarter 4.7.7.** Our ci.yml had job-level `env: CI_ENVIRONMENT: testing`, triggering exactly that. Paths.php/spark/Constants.php verified byte-identical to stock (not our drift). Fix: removed job-level CI_ENVIRONMENT (phpunit.xml already sets it via its own `<server>` entry for the test step); `.env` for migrations switched to `CI_ENVIRONMENT=development`. LESSON: never run `spark` under a testing environment in CI; reserve testing env for phpunit (its bootstrap defines SUPPORTPATH).
- Sandbox note: `fontmarket-upstream/zai-fontmarket/vendor/` is GONE (sandbox recycled; only app/composer.lock remain) — re-extract vendor from `/home/z/my-project/upload/zai-fontmarket.zip` (done into /tmp/zfm) when the read-only framework API reference is needed again.
- **Audit wave 3 (run 50245060498): env fix worked (job env removed → step 8 re-ran) → NEW fatal, now OUR code: `A void method must not return a value in modules/Analytics/Config/Services.php line 82` — arrow function `static fn (DomainEvent $event): void => self::domainEventRecorder()->recordDomainEvent($event)` implicitly returns the expression → conflicts with `: void`.** PHP classic gotcha, surfaced by `php spark list` (registerModules boot loads every module Config/Services). Grep across the whole tree found NO other `: void =>` occurrence (sole latent instance). Fix: statement-block closure `static function (DomainEvent $event): void { ...; }`; doc snippet in DomainEventRecorder.php updated + NOTE recorded so the pattern is never copied again. LESSON: never write `fn (): void => expr` — always `function (): void { ... }` when a void closure body is needed.
- **Audit wave 4 (runs 50245411413 → 50245909053): `spark list` still failed but SILENTLY (`""` + exit 1) — root cause of the silence: gate ran BEFORE the .env write → CI_ENVIRONMENT unset → production env → error handler suppressed the message.** ci.yml fixed: .env written BEFORE the gate (development boot = verbose JSON trace). With verbosity, the real error surfaced: `ErrorException: Undefined property: Config\Cache::$cacheQueryString` (ResponseCache.php:50 reads it during CodeIgniter::__construct). **Systematic config audit pass added**: property-set diff of ALL app/Config/*.php vs stock — ONLY Cache.php drifted (missing `cacheQueryString` + `cacheStatusCodes`); every other custom config has complete stock property sets. Both properties restored. LESSON: any custom-re-authored config MUST keep the full stock property set (framework reads properties beyond what the app uses); run the property-diff check before pushing config changes.
- **Audit wave 5 (run 50246382694): Cache fix landed → boot advanced to route loading → `[Error] Call to undefined method CodeIgniter\Router\RouteCollection::set404()` at APPPATH/Config/Routes.php:50 — pure API drift in our custom Routes.php.** Correct 4.7.7 API: `set404Override(callable)`. Router-call sweep across app/Config/Routes.php + all 16 module Config/Routes.php: calls used = get/group/post/setAutoRoute/set404 — ONLY set404 is drift (rest are valid framework methods). Fixed to `set404Override`. LESSON: run the router-API sweep before shipping route files.
- **Audit wave 6 (run 50246825963 — MAJOR MILESTONE: install gate ✓ AND `spark migrate --all` ✓ = full migration chain 0001→1500 + Shield/Settings/Queue vendor tables applied on MySQL 8.4).** Frontier now step 11 phpunit — fatal at TEST FILE LOAD: `Access level to ...UserProfileMigrationTest::$db must be protected (as in CodeIgniter\Test\CIUnitTestCase) or weaker` — child `private BaseConnection $db` narrowing parent `protected $db`. Property-inheritance sweep over ALL 217 test files vs CIUnitTestCase property set: exactly ONE conflict (this file). Fix: child property renamed `$db` → `$conn` (avoids the parent slot entirely rather than redeclaring). LESSON: never name child test properties after ancestor slots ($db, $forge, $migrations, $seeder, $routes, $session, $headers, $app, $clean...); prefix or rename.
- **Audit wave 7 (run 50247327292): next phpunit load fatal — `Class "Tests\Unit\Modules\Checkout\TestCase" not found` at CheckoutSessionStatusTest.php:20 — the file said `extends TestCase` WITHOUT `use Tests\Support\TestCase;` (unqualified name resolved in-file namespace).** Missing-import sweep across all test files: CheckoutSessionStatusTest.php = the ONLY true case (10 other flags were sweep-regex false positives; all verified to have proper use statements). Fix: import added. phpunit suite load should now complete; next failures will be REAL test execution outcomes (assertion/expectation failures — the WAV-01-authored-never-executed debt).
- **Audit wave 8 (run 50247881775): THE SUITE RAN — 897 tests total, reached ~14% (126) before a MID-RUN fatal: `Declaration of Common\Filter\ActorContextFilter::before(... ?array $arguments = null) must be compatible with CodeIgniter\Filters\FilterInterface::before(... $arguments = null)`** — parameter-type narrowing (untyped interface param cannot be re-declared `?array`). Both before() and after() of ActorContextFilter fixed to untyped `$arguments = null` (matching the 4.7.7 FilterInterface). Sweep: ActorContextFilter is the ONLY authored FilterInterface impl (no module filters). NOTE: dot-line showed a sea of E's (test-level errors caught per-test by phpunit — the actual per-test failure report only prints at suite END, so it arrives once the run completes). Command run() return types (`: void`/`: int` vs untyped parent) are NOT fatales — proven empirically: spark list (which instantiates all 11 module commands) has been passing since wave 5.
- **Audit wave 9 (run 50248511541): suite advanced to 35% (315/897) → next lazy-load fatal: `Tests\Support\Admin\FixedClock contains 1 abstract method ... (Common\Time\Clock::nowString)` — the ONLY Clock implementor (of 13) missing nowString().** Fixed with `$this->now->format('Y-m-d H:i:s')`. Generic static sweep (all our kernel/module interface implementors vs interface method sets): ZERO remaining suspects after this fix. Suite frontier beyond 35%: Settings/Integration tests + the full per-test error report at suite END (the sea of E's = systemic per-test errors, cause lands with that report).
- **Audit wave 10 (run 50249277097): suite advanced to 56% (504/897) → next lazy-load fatal: `Type of Modules\Payment\Infrastructure\Models\PaymentAttemptModel::$casts must be array (as in class CodeIgniter\BaseModel)` — SYSTEMIC: 28 module Models re-declared `protected $casts = [...]` WITHOUT the `array` type annotation while BaseModel 4.7.7 declares `protected array $casts`** (untyped redeclaration of a TYPED parent property = load fatal). Bulk-fixed all 28 (regex `protected $casts` → `protected array $casts`); BaseModel property-conflict sweep re-run = ZERO remaining. PROCESS BUG + LESSON: the first bulk push loop used WRONG paths (missing `Infrastructure/Models` segment) — commit c185d21 carried only the MEMORY note; caught and immediately corrected by commit 8d90905 (28 files landed). LESSONS: (a) verify the file list of a bulk commit (`git status --short`) BEFORE pushing; (b) model property redeclarations must match the parent's type annotation exactly — the BaseModel property sweep belongs in the pre-push checklist.
- **Audit wave 11 (run 50249870567): suite advanced to 84% (756/897) → next lazy-load fatal: `Cannot redeclare Tests\Support\Order\InMemoryOrderRepository::listForOrder()` — the double implemented BOTH OrderItemRepositoryInterface and OrderStatusHistoryRepositoryInterface, which EACH declare `listForOrder(int): array` (same signature, different semantics) — a single PHP class CANNOT implement both (method collision).** Fix: history seam split into new `Tests\Support\Order\InMemoryOrderStatusHistoryRepository` (own file, same semantics); InMemoryOrderRepository now implements only orders+items; PlaceOrderTest rewired (`$this->histories` passed as PlaceOrder's 2nd ctor arg; history assertion reads the new double). Dangling-reference sweep: clean. LESSON: when two module interfaces share a method signature, a combined test double is impossible — split the double per interface.
- **Audit wave 12 (run 50250561415): THE SUITE COMPLETED — Tests: 897, Assertions: 1783, Errors: 428, Failures: 38, Risky: 7.** Full error report extracted; root causes of the error mass (7 mechanical fixes applied in one batch): (1) **`db()`/`forge()` are NOT CI4 4.7.7 helpers** (Common.php defines `db_connect()` only; ~200 test-support call sites) → added `db()`/`forge()` shims in app/Common/functions.php (Autoload::$files, all lanes). NOTE: an earlier bulk `use function` import patch (66 files) was WRONG (PHP unqualified function calls fall back to global — imports never needed) and was fully reverted. (2) **Migration classes not autoloadable**: composer.json `exclude-from-classmap: **/Database/Migrations/**` + timestamped filenames break PSR-4 → classmap now emptied so `new CreateNotificationTables()` resolves (54 errors). (3) `TransitionGuard::assert()` typed `Stringable|string` — enums implement neither (37 TypeErrors) → now `Stringable|string|UnitEnum` with keyOf() normalization (BackedEnum->value, pure enum->name). (4) Shield CSRF: `Config\Security::$csrfProtection` must be 'session' (14 SecurityExceptions) → set with deviation comment. (5) Docblock traps: `markRefund*/markDisputed` — the `*/` TERMINATES the comment mid-line, remainder parses as code = ParseError "Unmatched ')'" (26 errors, 2 files: OrderStatusMutationInterface + MutateOrderStatus) — reworded. (6) Admin controllers missing `use CodeIgniter\Controller;` → relative resolves to `Modules\Admin\Presentation\Admin\CodeIgniter\Controller` (10 errors) — imports added. LESSONS: never write `*/` inside docblock text; `use` imports matter for CLASSES (relative extends), never for unqualified FUNCTION calls; migration-class instantiation needs classmap (or require).
- Remaining post-batch debt (expected ~90 errors): InitiateCheckout ctor seam mismatch (12), UploadLifecycle writeTempFile null arg (4), no-such-table SQLite lane (15), assorted assertion failures (38) + risky (7). NEXT SESSION resume point: push this batch, re-run CI, then audit the remaining failures from the fresh report.
- **Audit wave 13 (run 50251840855, first mechanical batch = PARTIAL effect: 428E→404E, 38F→19F): two root causes of the incomplete effect found & fixed.** (1) **app/Common/functions.php had `namespace Common;` → the `db()`/`forge()` shims defined `Common\db`, NOT the global** (unqualified calls fall back to the GLOBAL scope) — namespace removed, all helpers (asset/money_fmt/db/forge) are now truly global (this also fixes latent view-lane fatals for asset()). (2) **composer PSR-4 optimization only indexes filename-conforming files** — timestamped migration files (`2026-12-18-1200_X.php`) never enter the classmap → added explicit `"classmap": ["modules"]` (full scan, filename-independent) → migration classes now autoloadable. Also fixed this wave: `auth()->check()` requires an argument in Shield 1.5 → `auth()->loggedIn()` (stable argless API) in ActorContextFactory + both layout views; StubCartReadQuery::cart() factory returned the CartView instead of the stub wrapper → callers got TypeErrors → factory now returns `new self(view(...))`.
- **Audit wave 14 (run 50252728693): the db() fix UNLOCKED the Search lane → NEW fatal: `FakeBuilder::join()` signature incompatible with BaseBuilder (typed `$condition` narrowing untyped `$cond`).** Aligned all four drifted overrides against vendor 4.7.7: join (`$condition` untyped), limit (?int = null), like/orLike (string `$value = ''`). FakeBuilder is the only custom framework-extending test double (stock ExampleModel/ConfigReader verbatim; StubDomainEvent extends our own kernel). LESSON: every framework-extending test double needs a signature diff vs vendor before shipping.
- **Audit wave 15 (run 50253421045, 353E/30F, 2054 assertions): two subtle resolution rules surfaced.** (1) **`use CodeIgniter\Controller;` does NOT cover the reference `extends CodeIgniter\Controller`** — imports bind to the UNQUALIFIED alias (`Controller`); a QUALIFIED reference (backslash mid-name) resolves the first segment against import ALIASES only → fell back to current namespace → "Class ...Admin\CodeIgniter\Controller not found" persisted DESPITE the import being present on remote (verified via contents API). Fix: `extends Controller` (3 Admin controllers). LESSON: import + use the unqualified alias, or leading-backslash FQCN. (2) **Shield's internals call `setting()` — codeigniter4/settings has NO composer files-autoload; the helper lives at `src/Helpers/setting_helper.php` (SINGULAR 'setting')** — now required from app/Common/functions.php with is_file guard (all lanes). Remaining top categories for the next remediation phase: SQLite-lane fixture issues (117× users stub 'email' column, 62× stage idempotence 'db_categories already exists', ~30× other no-such-table/table-missing), Shield users stub column set, UploadLifecycle writeTempFile null (4), PaymentAttempt 'PA-' prefix assertions (7), assorted.
- **Audit CLOSEOUT (run 50254666020 = wave-15 effect: 346E/30F/7R, 2067 assertions — setting() category GONE; Shield config keys `allowRemembering` (28) + `rememberCookieName` (22) surfaced = Config\Auth drift vs Shield 1.5).** Audit deliverable written: `/home/z/my-project/download/CI-AUDIT-REPORT.md` (15 root-cause waves, before/after numbers, remaining-debt categories + recommendations). CI now: workflow parses, composer installs, gate boots, FULL migration chain applies on MySQL 8.4, phpunit runs the whole 897-test suite and prints the full report. NEXT-SESSION resume: remediation waves (Shield users-stub columns + Auth config keys, staging idempotence/prefix, feature-lane module migrations) — each category root-caused in the report; then npm build step (still skipped while tests fail).

## Session 2026-12-19 (resume 9): CI audit continuation — LOCAL PHP 8.4 reproduction + systemic test-lane fixes (334E→86E)

- User: "next" (continue the CI-failure audit). Remote state: e7f1055 (previous closeout claimed "full pipeline restored" but Actions still red: Tests: 897, Errors: 307, Failures: 33).
- **Environment breakthrough: PHP 8.4.27 + composer installed LOCALLY in the sandbox** (Debian 13 pool .debs via dpkg -x into /home/z/php-root: php8.4-{cli,common,sqlite3,mbstring,xml,intl,curl,readline} + libxml2-16/libsodium26/libargon2; composer.phar; PHPRC php.ini with pdo_sqlite/dom/etc.). `composer install` (57 pkgs, no composer.lock committed — CI resolves fresh too) → **the full 897-test suite now runs offline locally** (~20s/run) instead of a ~2min push-per-iteration CI loop. This unlocked 15+ remediation waves in one session.
- **Baseline reproduced locally: Tests: 897, Errors: 334, Failures: 21, Risky: 7** (mysqli-ext-missing locally ≈ the MySQL-lane errors on CI).
- **WAVE-16 systemic root causes (all fixed this session, commit 51bf296):**
  1. **db()/forge() shims passed the LITERAL group 'default'** → MySQL lane under phpunit while everything else resolved defaultGroup='tests' (SQLite): staging wrote MySQL, guards wrote SQLite (the 117× users-email + "table already exists" + missing-table families). Fix: nullable default → connect(null) resolves defaultGroup. 
  2. **Config\Database under testing now aliases the default group onto the tests lane + tests moved from ':memory:' to a shared FILE** (writable/test-db.sqlite) — models resolve literal 'default' (Model::initialize → Database::connect($this->DBGroup)); two :memory: instances would see two DIFFERENT empty DBs. tests/bootstrap.php (new) deletes the stale file per run then requires the framework bootstrap; phpunit.xml bootstrap attr updated.
  3. **Migration filenames violated the runner regex** (4-digit His '0200' vs required 6-digit '020000') → `spark migrate --all` SILENTLY skipped ALL module migrations (only Shield/Settings/Queue ran — the CI migrate step output proved it). 17 files renamed + classmap re-dumped + in-repo filename references swept.
  4. **CreatePaymentTables double-index bug** (addKey + addUniqueKey on the same column → SQLite/MySQL index-name collision) — latent, first execution ever; this aborted the new once-migration mid-run.
  5. **CIUnitTestCase default $refresh=true is BATCH-GLOBAL** — DatabaseTestTrait::regressDatabase() → regress(0) reverts the WHOLE batch (its namespace is nulled inside!) → every setUp wiped the entire shared schema, then re-migrated only the class namespace → the 30× "db_users already exists"/57× "db_categories already exists" cascades. Fix: TestCase declares $refresh=false (ExampleDatabaseTest too); per-test isolation reimplemented as ROW cleanup.
  6. **Shared persistent schema architecture (tests/_support/Table.php)**: TestCase::setUp runs ALL namespaces' migrations ONCE via the runner (tracked in db_migrations) + ALTERs Shield users with nullable email (staging fixtures write users.email; RegisterLoginFlow needs the real Shield schema); TestCase::tearDown clears rows FK-safe child-first (truncateMaster, PRAGMA foreign_keys toggled). Every _support regressAll()/test tearDown down() converted from DDL DROPS (which abort partway under FK=ON, stranding half-dropped schemas) to row cleanup. Direct `(new CreateX())->up()` calls guarded with Table::exists; framework tableExists(name,false) is prefix-blind (queries sqlite_master UN-prefixed) → custom prefix-aware probe.
  7. **TestResponse::assertStatus() returns void in CI 4.7** — 22 `->assertStatus()->assertSee()` chains (7 files) errored "assertSee on null"; split into statements (transform script, 3 files restored from clone after a bad regex pass).
  8. **Builder::insertID() exists only on MySQLi Builder** — 7 Finance repositories called `$builder->insertID()` → moved to `$this->model->db->insertID()`.
  9. is_natural_not_zero → is_natural_no_zero; missing Shield NoAuth filter recreated (App\Filters\NoAuth); PageRequest::of() factory (private ctor); payment fixture PA- prefix/22-char object keys normalized; LicenseTemplate::draft arity; fixtures idempotent (family/product/category/tag/licenseTemplate); products.font_family_id is UNIQUE 1:1 — tests stage one family per product; ExampleSeeder seedOnce=false.
- **Audit instrumentation kept (env-gated, default inert): FM_DEBUG_MIGRATE=1 swaps in Tests\Support\DebugMigrationRunner (app/Config/Services.php override) which logs every regress() + table diff per tearDown — the tool that attributed the wipe cascade.**
- **Final local state: Tests: 897, Assertions: 2953, Errors: 86, Failures: 51, Risky: 4** (from 334E/21F/7R). Pushed as 51bf296 (85 files: 5 app/kernel, 17 migration renames, 7 Finance repos, 60+ test/support files). CI run 50448668979 triggered.
- **Remaining debt (next session):** ~86E/51F/4R tail — per-fixture parents (FK 19×, analytics_events 4× "no such table" pending attribution), app-level failures (16× "Response is not a redirect", 4× 403-vs-200, PaymentAttempt PA- 7×, Array-to-string), risky 4, output-buffer 3. Each needs individual test/app review; infra is now sound (the whole suite executes end-to-end on the shared schema).
- Sandbox note: PHP prefix at /home/z/php-root (PATH+PHPRC+LD_LIBRARY_PATH envs); re-clone staging to /tmp/fm-push when recycled; vendor/ rebuilds via composer install (~1 min).

## Session 2026-12-19 (resume 9, closeout): MySQL FK-type alignment — FULL migration chain green on CI

- CI run 50449481665 (4429f8d): **`spark migrate --all` now applies the COMPLETE chain on MySQL 8.4 — all 7 vendor package migrations + ALL 17 module migrations (Identity 000100 → Admin 150000) — "Migrations complete."** (first time ever; previously the 4-digit filename regex silently skipped every module migration). Steps: 13/14 green — composer, boot gate, FULL MySQL migration chain, npm install + build; ONLY step 11 (phpunit) remains red.
- Root causes of the MySQL FK failures surfaced serially once module migrations actually ran: **27 FK columns had types mismatched against their referenced columns** — user-reference columns (user_id/buyer_id/creator_id/actor_id/uploaded_by/changed_by/requested_by/approved_by: BIGINT 20 vs Shield users.id INT 11) and module-parent references (asset_id/font_family_id/asset_version_id/order_id: INT vs owning module BIGINT). MySQL 8 rejects mismatched FK pairs; SQLite ignores column types entirely — which is why only the CI MySQL migrate step caught these.
- Fixed via bulk conversion + a STATIC AUDIT SCRIPT (workspace `scripts/fk_type_audit.py`: zone-parses every migration's addField/addForeignKey, resolves referenced column (type, unsigned) — MySQL 8 ignores display widths so constraint is not compared — reports every mismatch; MISMATCH=0 now). Pre-push checklist item: run it whenever a migration changes.
- phpunit CI == local EXACTLY (897 tests, 2953/2954 assertions, 86E/51F/4R) — the local PHP lane is a faithful mirror; all further iteration can happen offline.
- Session pushes: 51bf296 (85-file systemic remediation) → 334946a (docs) → fc1e949 (user_profiles FK fix) → 4429f8d (27 FK type alignments + audit script). Remaining debt unchanged: 86E/51F/4R long tail (per-fixture parents, app-level 403/redirect/validation failures) — next session's remediation queue.

## Session 2026-12-19 (resume 10, wave 3): the 86E/51F/4R tail CLOSED — 897/897 green

Local reproduction (PHP prefix `/home/z/php-root`, php.ini at `/home/z/my-project/scripts/php-env/php.ini`) completed the interrupted wave-2 batch and closed the whole tail: **Tests: 897, Assertions: 3395, Errors: 0, Failures: 0, Risky: 0 — deterministic across two cold-start runs.**

### Systemic CI4 test-lane roots (production unaffected) — wave 3 finds

1. **Strict-mode transaction poison**: `BaseConnection::handleTransStatus()` flips `transStatus=false` on ANY failed query while `transDepth !== 0`, and in strict mode (the default) neither `transComplete()` nor `transRollback()` ever resets it. One caught-and-expected UNIQUE violation early in the suite then made every later `transComplete()` silently roll back (Cart "0 rows", Finance "append rolled back", Order counts "undefined key"). `TestCase::setUp` now `resetTransStatus()`es BOTH shared instances ('tests' + aliased 'default') per test.
2. **Silent-swallow inside transactions**: `BaseConnection::query()` does NOT throw for statements that fail inside a transaction unless `transException` is enabled — unique/FK violations landed as `insertID=0` + a flagged status and the app's authored try/catch contracts never fired (Order idempotency, Catalog slug, Payment webhook duplicates). `transException(true)` restored per test on both instances.
3. **One shared Response object per test**: `FeatureTestTrait` reuses `$this->app` across `call()`s; a later request MUTATES the earlier TestResponse's body (webhook first/second answers read identical). Assert each response BEFORE firing the next request.
4. **Flash never survives POST→GET**: `call()` blanks `$_SESSION` per request and restores the pre-test snapshot after — flash/old-input written by a POST never reach the follow-up GET. `failedLoginPage()` re-seeds the POST's flash payload via `withSession()`.
5. **Stale authorizer mock**: `ActorContextFilter` `injectMock()`s the request-scoped authorizer; the LAST injected instance survives into later unit tests (a stale admin denies nothing). `TestCase::setUp` resets authorizer/actorContext so every test starts from the guest default.
6. **DOMParser selector syntax**: attribute values must be UNQUOTED (`input[name=password]`); `input[name="password"]` builds invalid XPath → `query()` returns false → `$result->length` ErrorException.

### App bugs (production-relevant)

- **`viewModelBase() + ['permissionDenied' => true]`**: the PHP array union keeps the LEFT operand's `false` and silently discards the override — the 403 denied state never rendered its message (License/Notification/Settings admin controllers). Now explicit assignments.
- **Search raw fragments bypass CI4 prefixing**: the tag-name EXISTS and font_styles EXISTS subqueries referenced unprefixed table/column names — "no such table: product_tag_map"/"no such column: products.id" on the `db_` test lane (SQLite ignored them only because the query died before the joins). All raw fragment table names now `prefixTable()`ed manually.
- **`countsForOrderIds` zero-fill**: GROUP BY only yields groups WITH rows — requested ids without item rows must still resolve (callers read per-order counts).
- **Search validation vs controller contract**: the `sort` validation rule rejected unknown sorts as an error state before the controller's designed fall-back-to-default could run; removed from the rule array (PageRequest's allowlist + controller catch stay authoritative).
- **View text nodes**: the search pagination summary was split across text nodes by newlines — CI4 `assertSee` XPath text matching cannot span nodes; one contiguous line now.

### Fixture/test corrections

- `orderItemRow` supplies `created_at` (NOT NULL, no default) and keeps `license_snapshot` DECODED (seam contract; `insertOrderFixture()` re-encodes for storage).
- UserProfileMigrationTest users staging idempotent; model round-trip asserts the canonical raw-row + `fromRow()` hydration shape (CI4 plain-class returnType hydration sets SNAKE_CASE keys, never camelCase).
- Catalog slug-unique test probes with a raw duplicate insert (the staging helper is idempotent on slug and can never exercise the physical index); PublicCatalog stub seeded (template 21/22) + control product moved into the filter test; Taxonomy kind-isolation probe ids disambiguated (per-table autoincrement both = 1 otherwise); Analytics since-boundary expectation aligned (the pre-window row is excluded, count 2); DatabaseOutbox event fixed `occurred_at` + NAN payload (closures silently encode as `{}` — no JsonException); `payment_webhook_events`/`notification_templates`/`user_profiles`/`creator_profiles`/`auth_logins*`/`factories`/`queue_jobs*` added to `truncateMaster()`.

Sandbox reminders: PHP prefix `/home/z/php-root`; php.ini `scripts/php-env/php.ini` (extension_dir + pdo before pdo_sqlite, dom/tokenizer/xmlwriter for phpunit); wipe `writable/test-db.sqlite` for a CI-faithful cold run.

## Session 2026-12-20: wave-3 push completion — CI GREEN, audit CLOSED

- Continued the interrupted wave-3 re-land (remote sat at e128154 = old batch 1/11; sandbox had been recycled, /tmp/fm-push gone). Rebuilt staging from a fresh remote fetch, tar-overlaid the local tree (minus `composer.lock` + `writable/test-db.sqlite` — offline-lane artifacts, never tracked), **normalized file modes first** (sandbox fs mounts everything 755; remote records 644 except `spark` 100755 — without this, `git add` stages 1055 phantom mode-changes), then landed the remaining 65-file delta as 5 logical commits (app+modules 25 / tests support+arch+unit 11 / integration 14 / feature 13 / docs 2; +779/−296).
- Classic PAT push (token: single-command URL only, `credential.helper` cleared, output redacted — never on disk): fast-forward `e128154..ceebfb6`, no force.
- **Remote CI run 50519341693 on ceebfb6: completed `success` — the first fully green pipeline (composer 71 pkgs → ADR-0014 install gate → migrate --all 24 migrations on MySQL 8.4 → phpunit 897/897 → vite build).** Audit of "ci action fail" CLOSED end-to-end: 428E → 0.
- `scripts/verify_zero_diff.py` default SHA now ceebfb6 + whitelist of the 2 known local-only artifacts (verdict reads ZERO-DIFF again). LESSON: sandbox-recycled sessions must re-verify file MODES against `git ls-tree` before staging, not only blob hashes (hash-object is mode-blind — the python delta showed a clean 65 while git status showed 1055).

## Session 2026-12-20 (cont.): external review reconciled — all docs updated, PRD v2.2 adopted

- User delivered two external audit documents (archived verbatim under `docs/external/`): **GITHUB-PRD-CODE-COMPARISON.md** (repo inspection at commit `3aaa521` — the LAST commit before the wave-3 batch; CI run #26 `50449749519` with 86E/51F/4R) and **CODEIGNITER4-DOCS-MAP-FONTMARKET.md** (official User-Guide → FontMarket policy map). Every finding triaged against post-wave-3 main `03f368d`: P0-1 CI red → RESOLVED (runs 50519341693/50519740494 success); P0-2 ActorContext discarded-by-filter → RESOLVED (wave-3 injectMock rebind; counter-test gap noted); P0-4 migration naming → PARTIAL (validator/clean-DB gate open); P0-3 AssetQuery N+1, P1-1 PublicCatalog license fan-out, P1-2 Analytics `db()` in Application layer → verified STILL OPEN (grep-confirmed line-level); P1-3 storage/scanner production posture → POLICY OPEN; P1-4 test DB hygiene → largely resolved by wave 2/3 + README wording fixed this batch; P1-5/P1-6 → open (instrumentation / workflow `if: always()`); P2-1 PRD drift → resolved (v2.2 imported); P2-2 composer.lock → policy documented; P2-3 PLAN labels → clarified. Full triage: `docs/EXTERNAL-REVIEW-RECONCILIATION.md`.
- **PRD v2.2 imported as authoritative** (`docs/PRD-v2.2.md`, header corrected to Version 2.2/18 Dec — the external file's header still said 2.0 despite its changelog); v2.1 → `docs/history/PRD-v2.1.md`. Diff verified: v2.2 = v2.1 + changelog row + §29 (migration naming/discovery/clean-DB gate) ONLY — so every § reference in ADRs/older docs still resolves; ADR historical citations of `docs/PRD-v2.1.md` intentionally NOT rewritten (pointer rule documented in the reconciliation §4).
- **Evidence-tier upgrade adopted project-wide** (external recommendation): authored → local-passed → CI-passed → owner-verified. README banner + CHECKPOINTS (all rows NEEDS_REVIEW → CI-GREEN) + ROADMAP phases now hold the CI-passed tier; DONE still requires owner execution + performance evidence fields (N+1/EXPLAIN — open).
- CONVENTIONS: six-digit migration rule + PLAN-schedule-label distinction; test-lane description fixed (shared-file SQLite, NOT in-memory); composer.lock policy section; 10-point pre-push checklist distilled from the CI-audit static sweeps.
- ROADMAP: ERN-1..ERN-10 backlog registered from the external audit (open items with exit conditions + priorities) feeding Phase 6.

## Session 2026-12-20 (cont.): ERN P0 batch executed — ERN-1/2/3 CLOSED, suite 910/910

- User ordered the ERN backlog execution "P0 dulu". Sandbox had been recycled again: /home/z/php-root (Debian-pool PHP 8.4 runtime) and vendor/ both gone → re-provisioned (php8.4.28 debs: cli/common/mbstring/intl/xml/sqlite3/curl/mysql extracted to /home/z/php-root; composer.phar 2.11.4; composer install via lock → 897/897 baseline green restored before any edit).
- **ERN-1 (AssetQuery N+1)**: `findLatestByAssetIds()` + `countByAssetIds()` added to `AssetVersionRepositoryInterface` (single-statement contract; ordered-then-first-per-asset + grouped COUNT with zero-fill in the SQL repo; contract-faithful implementations in both test fakes). `AssetQuery::listByOwner()`/`recentVersionsByOwner()` rewritten to two batched reads; early return on empty pages issues NO version reads at all. Regression gate `AssetQueryBatchReadsTest` (integration, real SQL repo wrapped in `CountingAssetVersionRepository` spy): 55 owned assets (+2 other-owner, +1 versionless) prove exactly 1 latest-read + 1 count-read + ZERO `findLatestByAssetId`/`listByAssetId` calls at page sizes 1/10/50/max, with row-level latest_status/version_count correctness including the versionless ('initiated'/0) edge and empty-page zero-reads case.
- **ERN-2 (ActorContext ≤1 build/request)**: `ActorContextFactory` gains a process-wide build counter (`buildCount()`/`resetBuildCount()` — zero behavior change, also reusable for ERN-7 later). Feature test `ActorContextSingleBuildTest`: public guest page, guest→login redirect, FULL authenticated creator-assets page, and sequential requests each build EXACTLY once; sharing smoke asserts the filter-bound `service('actorContext')` reflects the current request (guest snapshot would deny the creator).
- **ERN-3 (inventory validator + clean-DB gate, PRD §29.3/§29.4)**: new `Common\Migrations\MigrationInventory` — discovery mirrors MigrationRunner::findMigrations() for `--all` EXACTLY (autoloader namespace keys + locator listNamespaceFiles + locator getClassname), validates the locked runner regex (verbatim `/\A(\d{4}[_-]?\d{2}[_-]?\d{2}[_-]?\d{6})_(\w+)\z/`), FQCN/namespace/class-vs-filename consistency, duplicate version prefixes + duplicate classes; invalid files are SEEN (the runner silently skips them — that's the failure mode). New `spark migrations:gate inventory|pre|post` (app/Commands): inventory = validator (+ per-namespace summary evidence); pre = clean-DB assertion (only `migrations` metadata allowed); post = 59-table manifest + FK≥70 + unique≥40 floors + history==inventory (no pending, no orphans, no version drift). Driver-aware counters (MySQLi information_schema / SQLite3 PRAGMA). Fail-closed proven locally on a disposable SQLite: pre passes only when clean, post passes only after `migrate --all` (24 migrations), both negative cases exit 1. CI: steps inventory → pre → migrate --all → post → `migrate:status` no-pending grep → `migration-gate-evidence` artifact upload (if: always) per PRD §29.7. Phpunit lane: `tests/architecture/MigrationInventoryTest` (3 tests) so the SQLite lane also fails on invalid files.
- Gotchas hit: SQLite `insertBatch` insertID() returns the LAST row id (read ids back instead of guessing ranges); ObjectKey opaque segment is exactly 22 alnum chars (`[0-9A-Za-z]{22}` — 'a53-v2' style keys get rejected); docblock `auth_*/users` closes the comment early; CI4 BaseConnection has NO getName() — use $db->DBDriver; the `factories` table is the stock Tests\Support example migration (test-lane only, excluded from the production manifest of 59 tables).
- Suite: 910 tests / 3826 assertions, 0E/0F/0R locally (897 + 6 + 4 + 3). Docs updated: ROADMAP (ERN-1/2/3 CLOSED), CHECKPOINTS (ERN batch note; N+1 regression field for the asset listing now produced by the suite), EXTERNAL-REVIEW-RECONCILIATION (statuses), PROGRESS row, README banner.

## Session 2026-12-20 (cont.): ERN P0 closeout — CI run 44 GREEN, ci.yml grep lesson

- MCP GitHub App cannot write `.github/workflows/` (403 "Resource not accessible by integration"; the App lacks the `workflows` scope) while plain code files push fine — root cause of the intermittent-looking 403s during the ERN batch (every failed batch contained ci.yml; every successful one did not). ci.yml moved via the classic PAT contents API (upload/git.env, scopes repo+workflow — same route as 7b2581c); docs batches pushed cleanly via the git-data API script (scripts/push_docs_batch.py, one commit per batch, byte-exact verify). LESSON: keep workflow-file pushes on the PAT lane, code/docs on the MCP lane.
- **CI grep lesson**: `grep -- '---'` on CLI table output false-positives on the BORDER lines (`+----+` contains dash runs). The pending-row detector must match a dash-only CELL: `[|][[:space:]]+---[[:space:]]+[|]` (validated against both pending and applied row shapes before pushing 9eb61f9).
- Split-push artifacts are visible in CI history: run 38 (8d43a20) red because the MigrationInventoryTest file landed one commit before its MigrationInventory class (the 403 forced the split). Runs 41–43 red purely on the grep bug — the gate steps themselves (inventory/pre/migrate/post) were already green in those runs, with the migrate:status table showing all 24 migrations applied. Run 44 = the acceptance evidence.
- Final CI evidence (run 44, id 50527186404 @ 9eb61f9): inventory 24 files / 17 namespaces; pre clean; migrate --all complete; post 59 tables / 75 FK (MySQL counts PK-backed unique FKs; floor 70) / 99 unique indexes (MySQL counts PK indexes; floor 40) / history 24 == inventory 24; migrate:status no pending; phpunit 910/910 (3827 assertions); npm build.

## Session 2026-12-20 (session 4): ERN-4..ERN-10 executed — external-review backlog FULLY CLOSED, every commit CI-green

- Sandbox recycled again → re-provisioned php-root from the Debian pool (php8.4.28-1~deb13u1: cli/common/mbstring/intl/xml/sqlite3/curl/mysql), composer install by the local lock, 910/910 baseline restored before any edit. Suite ended the session at **929/929 (3966 assertions local / 3967 CI-MySQL)**.
- **ERN-4**: `LicenseOptionQueryInterface::findMany()` (+ `LicenseTemplateRepositoryInterface::findMany()` one-statement WHERE id IN) — PublicCatalogQuery detail projection resolves template names in ONE seam read; `PublicCatalogDetailBudgetTest` (3 counting spies on the license/options/styles seams) proves the FIXED 7-read detail budget at 1/2/4/8 options × 1/3/6 styles + zero-options no-read.
- **ERN-5**: Analytics aggregates sunk to `AnalyticsAggregateReadInterface` + `DatabaseAnalyticsAggregateRead`; the audit only flagged Analytics but the same violation class existed in `Admin\UsersMonitorQuery` — closed BOTH (UsersMonitorReadInterface + DatabaseUsersMonitorRead). `topActors` limit clamped [1, MAX_TOP_ACTOR_LIMIT=100]. Architecture guard `NoRawDbCallsInApplicationQueriesTest` scans modules/*/Application/Queries for raw DB tokens (scope: read-model Queries only; `RequestDownload`'s transaction orchestration is Commands — documented scope note in the ledger).
- **ERN-6**: `Common\Boot\ProductionPostureGuard` — KEY DISCOVERY: **CI 4.7's `pre_system` event NEVER fires on the spark CLI path** (Boot::bootSpark never calls CodeIgniter::run(); empirically proven with a file marker). Guard therefore wired at BOTH entries: web Events.php pre_system + a pre-boot block in the repo `spark` file (vendor/autoload + CodeIgniter\Config\DotEnv::load + guard). Guard must stay framework-independent (env()/log_message undefined before loadCommonFunctions — resolve $_ENV/$_SERVER/getenv directly, error_log fallback). Fail-closed proven: production unack → exit 255 RuntimeException; ack → boots + loud log; dev → clean. Acknowledgment seam: `FONTMARKET_ACK_UNSAFE_POSTURE`.
- **ERN-7**: `RenderPathZeroCallsTest` — **CI4 4.7 has NO query counter in BaseConnection, but fires a `DBQuery` event per statement** (that's the toolbar's seam) → Events::on('DBQuery') counting listener + ERN-2 ActorContextFactory build counter (exactly 1 RBAC build/request) + CountingStorageAdapter spy bound via Asset Services (static counter — bind() constructs bound classes zero-arg). Statement count asserted CONSTANT across 1/10/max rows on catalog listing / product detail / search (per-row work would scale).
- **ERN-8**: ci.yml frontend build `if: always()` (PAT contents-API lane; push_ci_yml.py parameterized).
- **ERN-9**: **ADR-0017 ACCEPTED — composer.lock committed** (policy flipped in CONVENTIONS/.gitignore; .gitignore never actually ignored it — the old note was comment-only).
- **ERN-10**: `docs/TRACEABILITY.md` generated (PRD-v2.2 row regex × @covers docblocks): 59 PRD IDs / 9 families / 14 repo-internal tokens in appendix; coverage review CLOSED 6 tag gaps (AUTH-005, AUTH-006 impl tag, LIC-002, PAY-006, CAT-005 + specimen render assertion); 2 REVIEWED gaps stay honest (AUTH-002 untested reset-password flow + email verification not authored; CAT-009 MAY priority out of MVP scope).
- **Session gotchas**: assertSee()'s 2nd arg is a CSS SELECTOR, not a message — passing prose creates invalid XPath → "property length on false" ErrorException (hit twice; the DOMParser line number gives it away). CI4's DotEnv is `CodeIgniter\Config\DotEnv`. The users table is NEVER truncated across the suite (Table::truncateMaster explicitly skips it) → users-monitor fixtures are idempotent + relative assertions only. CI phpunit runs on MySQL (FK-enforced — never seed FK-violating rows in integration lanes). `spark` is the one repo file recorded 100755 — the git-data tree push script now carries a MODE_OVERRIDES map.
- CI evidence: every batch commit's run green — 50631423968 (4a046d6) / 50631463059 (8a23eb0) / 50632272263 (8f93ba3) / 50632635464 (533252a) / 50632674695 (de991eb) / 50632767854 (89bb683) / 50633125606 (497f365, FINAL: locked install → full migration gate chain → phpunit 929/3967 on MySQL 8.4 → ERN-8 if:always build). Job-log fetch: the jobs/logs endpoint 401s through urllib because the auth header is dropped on the cross-host redirect — fetch the Location URL WITHOUT auth, then grep the text.
- Remaining open items are all owner-side: WAV-01 execution, EXPLAIN plans, production adapters (S3/AV) behind the now-explicit acknowledgment seam, AUTH-002 email-verification + reset-password test lane, CAT-009 MAY feature.

## Session 2026-12-20 (session 5): AUTH-002 closure — the last agent-side MUST gap closed, suite 944/944

- User ordered "Next" after ERN-4..10; remaining agent-side item was the AUTH-002 reviewed gap (TRACEABILITY: email verification NOT implemented + reset-password untested). Sandbox recycled again → re-provisioned php-root (8.4.28-1~deb13u1, scripts/provision_php.sh now persists the whole procedure) + composer install by lock; 929/929 baseline restored before any edit.
- **KEY VENDOR DISCOVERY (ADR-0014 posture vindicated): Shield 1.2 has NO password-reset token API.** The old `ShieldUserRepository::requestPasswordReset()/resetPassword()` called `generateResetToken()/verifyResetToken()` — methods that DO NOT EXIST on Shield's User entity; the Throwable catch silently swallowed the "call to undefined method" so the whole forgot/reset surface was a silent no-op. Email lookup `$provider->findByEmail()` is ALSO fictional — the real API is `findByCredentials(['email' => …])` (joins auth_identities, case-insensitive). Password UPDATE is real: `$user->fill(['password' => …]) + $provider->save()` → afterUpdate → saveEmailIdentity → `service('passwords')->hash()` into auth_identities.secret2.
- AUTH-002 mechanism: ONE table `identity_tokens` (user_id FK, purpose email_verify|password_reset, token_hash CHAR(64) UNIQUE = SHA-256 of the raw 64-hex token, expires_at, consumed_at) + `IdentityTokenPolicy` (TTL 24h verify / 1h reset — PRD-silent documented policy) + repository seam. Single active token per (user,purpose): deletePending before every issue; consumption sweeps the rest. `user_profiles.email_verified_at` records WHEN.
- **Security emails go SYNCHRONOUSLY through a new kernel seam, NOT the outbox**: the raw token exists only in the sent message body — an outbox row would persist it in the payload column, violating the AUTH-002 "never stored in plaintext" criterion. `EmailSenderInterface` therefore PROMOTED from Modules\Notification\Application\Contracts to `Common\Contracts` (+ `Common\Email\NullEmailSender` fallback + kernel `service('emailSender')`) — the outbox/audit kernel pattern (cross-module contracts live in the kernel, never module-to-module).
- Route design: `/auth/verify` sits OUTSIDE the noauth group — an emailed link must be consumable in ANY session state; `/account/verify` resend is session-filtered (self-service, actor id never from input).
- **Test-lane gotchas (session 5):**
  - `TestResponse::getHeader('Location')` returns null even when the inner response carries Location — use `TestResponse::getRedirectUrl()` (debugging this cost an hour: the controller HAD the redirect; only the helper was broken).
  - Feature-lane Shield state bleeds WITHIN a test too: a successful login memoizes STATE_LOGGED_IN in the process-shared Authentication cache, and the /auth/* `noauth` filter then bounces the "signed-in" request before the controller runs — reset session + authenticator-instance cache before EVERY auth-surface POST (`resetAuthState()` helper, mirror of TestCase::loginShieldUser internals).
  - The registration verification email lands on the spy at index 0 — a forgot/reset request's email is index 1 (token extraction regex `/token=([0-9a-f]{64})/` over the body).
  - `injectMock('emailSender', $spy)` on the KERNEL service + Identity Config\Services factories for the four commands are ALWAYS-FRESH (no sharedInstance cache) so the mock binds per request across the phpunit process.
  - SQLite lane: `spark` under default env boots "production" → ERN-6 guard refuses unsafe posture → local gate runs carry `FONTMARKET_ACK_UNSAFE_POSTURE=1`; gate validated on a disposable SQLite by temporarily pointing Config\Database::$default at SQLite3 (CI_ENVIRONMENT=testing route fails: the testing AutoloadConfig needs the framework test bootstrap).
- Gate evidence locally: inventory 26 files / 17 namespaces (24→26); pre clean; `migrate --all` applies 26; post = 60 tables / 75 FK / 43 unique indexes / history==inventory; post on empty DB fails closed (exit 1, missing 60).
- Suite: 944 tests / 4072 assertions, 0E/0F/0R local (+6 unit +5 verification flow +4 reset flow, and MigrationInventoryTest count 17→19). TRACEABILITY regenerated: 58/59 IDs test-covered; CAT-009 is the only reviewed gap left.
- CI evidence: run 50644146228 (4a9045f, code commit) `success`; run 50644221740 (e9bf841, interface deletion) `success` — phpunit 944 tests / 4073 assertions on MySQL 8.4; inventory 26 files / 17 namespaces; post gate 60 tables / 76 FK / 101 unique indexes (MySQL counts PK-backed FKs + PK indexes; SQLite local showed 75/43 — both above the floors). NOTE: the Actions runs filter needs FULL SHAs (7-char prefixes return empty).

## Session 2026-12-20 (session 6): CAT-009 Phase-6 opener — the last reviewed gap closed, 59/59 test-covered, suite 983/983

- User said "Next" with the ERN backlog + AUTH-002 already CLOSED (remote was ahead of the handover summary — always `list_commits` FIRST to sync state; the local stale clones (fontmarket / fontmarket-upstream) are authoring-era artifacts, do NOT trust them for state). Remaining agent-side work per TRACEABILITY/ROADMAP/EXTERNAL-REVIEW: CAT-009 (MAY, the single reviewed gap) + the EXPLAIN-plan evidence field (explicitly listed as the open agent-side field). Sandbox: fresh clone to fm-live via PAT remote (push = plain `git push origin main` — no MCP push_files needed), composer install by lock + `composer dump-autoload` (CRITICAL: composer.json classmaps `modules/` — a NEW migration class is NOT autoloadable until dump-autoload; "Class not found" on `(new CreateCollections())->up()` was exactly this), 944/944 baseline restored first.
- **CAT-009 design (PRD-faithful split)**: buyer wishlist-collections are POST-MVP (PRD §4.2/§6.11 ENG), so the row's MVP-faithful closure = (a) platform-curated public collections (admin/moderator surface, `catalog.collections.manage` — mirrors the taxonomy curation pattern 1:1) + (b) transparent related fonts per PRD §16.3 "berdasarkan kategori/tag yang transparan" = DERIVED (shared category/tag siblings), never curated rows. Acceptance "rekomendasi tidak boleh mengungkap produk yang tidak published" enforced in the READ SQL (sibling join carries status=published), not at write time (pre-curating drafts is a legitimate admin flow).
- **int-bool cast wants the RAW bool**: `toRow()` must pass `is_visible => $this->isVisible` (bool), NOT `? 1 : 0` — CI4's DataConverter IntBoolCast rejects an int INPUT with "Invalid value type: int" on insert (Category::toRow is the reference). Map-table rows written via plain `db()->table()` bypass model timestamps → NOT NULL `created_at` fails; write through the MODEL (timestamps framework-managed) or supply the columns explicitly.
- **PRAGMA foreign_key_list reports PREFIXED referenced-table names** (`db_collections`, not `collections`) — strip the prefix in assertions (and pass the prefixed table to the PRAGMA; unprefixed = silent empty result). `Table::exists` remains the prefix-correct probe.
- **products.font_family_id is UNIQUE (1:1 family↔product, REA-MAP §10)** — hit AGAIN when authoring fresh fixtures: multiple products sharing one family trip "UNIQUE constraint failed: db_products.font_family_id". `productInOwnFamily()` (one family per product, name derived from slug) is the fixture pattern.
- **assertSee()'s 2nd arg is a CSS SELECTOR** — third strike; prose second-args make DOMParser die with "property length on false". Also: PRAGMA-based FK probes on prefixed SQLite need the prefix in the pragma call itself.
- **Phase-6 EXPLAIN lane (the perf evidence field)**: `ExplainPlanTest` asserts index usage driver-portably (MySQL `type` != 'ALL'; SQLite QUERY-PLAN detail must contain 'USING' — a SCAN without USING fails). It immediately caught a REAL gap: the related-font derivation joins `product_category_map m2 ON m2.category_id = m1.category_id` — the composite PK (product_id, category_id) serves the product_id prefix only; SQLite full-scanned m2 (MySQL was masked by its implicit FK index). Fix: `forge->addKey('category_id'); $forge->processIndexes('product_category_map')` — processIndexes works on EXISTING tables on BOTH drivers (MySQL duplicate-with-FK-index is harmless).
- **Gate/local-lane protocol**: `.env` with `CI_ENVIRONMENT=development` + `database.default.DBDriver=SQLite3` + `database.default.database=/tmp/fm-gate.sqlite` boots spark locally for the full gate chain (inventory → pre → migrate --all → post) on SQLite — 62 tables / 77 FK / 45 unique there vs MySQL's 62/78/105 (driver counting differs; floors 70/40 stay safe). Delete `.env` after.
- CI evidence: run **50649791555** `success` on e19eb25 — 983 tests / 4177 assertions on MySQL 8.4; inventory 28/17; post gate 62 tables / 78 FK / 105 unique; history==inventory; ERN-8 if:always build. Job-log fetch: the Location redirect must be fetched WITHOUT the auth header (urllib drops it cross-host; curl -w redirect_url works).

## Session 2026-12-20 (session 7): Phase-6 cache-aside — PRD §15.2 + runbooks + k6

- Continuation order was "Next" after CAT-009; remaining registered Phase-6 agent-side items were the §15.2 cache-aside + load-test scaffold + runbooks (analytics funnel deferred as a larger standalone feature; coupon/promotion is owner-gated by the PRD itself). Sandbox re-synced from remote (fm-live clone IS the working tree — the old session-5 tree at /home/z/my-project/fontmarket was stale; `scripts/clone_live.sh` + composer install by lock restores a runnable baseline: 983/983 green before any edit).
- **KEY FRAMEWORK DISCOVERY: CIUnitTestCase injects a FRESH MockCache per test** (`setUpMethods` → `mockCache()` → `Services::injectMock('cache', new MockCache())`) — so cross-test cache bleed is structurally impossible in the suite. The REAL hazard is WITHIN one test method: feature tests seed rows directly (bypassing the commands that carry invalidation) and re-seed between requests of the same test (RenderPathZeroCallsTest's 1/10/max loop) — a warm cache would serve stale listings. Hence the CacheAside kernel bypasses under ENVIRONMENT=testing by default with the explicit `enable()/disable()` seam; the two dedicated lanes opt in (MockCache is then perfectly deterministic).
- In-process service resolution without an HTTP request: `pre_system` NEVER fires (module `Config\Services::register()` un-invoked) — page-driven feature tests get it free from their requests; direct-resolution lanes must call `\Config\Services::registerModules()` themselves (License's `$factories` starts EMPTY; Catalog's bindings work because register() only (re)asserts defaults that are also class-body defaults... no — Catalog works lazily too but the CROSS-MODULE licenseOptionQuery call needs License registered; registerModules() is the one-call mirror of production wiring).
- Cache design decisions that survived the first test run: entries are ViewModel-safe arrays/scalars ONLY (never DTO objects — serialize-readonly edge avoided via `ProductDetail::fromArray`); settings raw values get a `['v' => raw]` envelope because a stored null is indistinguishable from a miss in `get()`; `hash('xxh64', serialize([...]))` makes cheap deterministic key suffixes (xxh64 available since PHP 8.1); invalidation goes AFTER transCommit (rollback must never drop a live entry); negative reads (unknown slug) are never cached by contract.
- Actions-log evidence extraction (refined): the jobs `/logs` endpoint 302s to a signed blob; urllib drops the Authorization header cross-host → request with auth + NoRedirect handler → grab `Location` → fetch WITHOUT auth (script: `scripts/fetch_run_evidence.py`).
- House gotcha reconfirmed: `writable/test-db.sqlite` had been accidentally COMMITTED inside the CAT-009 batch push (the documented posture was "intentionally untracked") — untracked it as a standalone hygiene commit BEFORE the code commit; CI green after (as proven by all pre-session-6 runs, CI creates+migrates its own file).
- Push lane from this sandbox: plain `git push` on the cloned origin FAILS (no credential helper, remote URL stored clean) — push directly to a PAT-embedded remote URL (the token sits in the URL userinfo position; the URL itself is never written down, avoiding credential-shaped text in the tree: `git push` with the PAT-embedded target `…/aqrorder-spec/fontmarket.git` `main:main`).
- Local gate chain runner persisted: `scripts/local_gate_chain.sh` (temporarily patches `Config\Database::$default` to a disposable SQLite, runs inventory → pre → migrate --all → post with `FONTMARKET_ACK_UNSAFE_POSTURE=1`, restores the config via trap).
- CI evidence: run 50653611085 (192802d) `success` — 998 tests / **4231 assertions** on MySQL 8.4 (local showed 4230 — one assertion is driver/env-dependent, cosmetic), inventory 28/17, post gate 62/78/105, vite build green.

## Session 2026-12-21 (session 8): Phase-6 analytics funnel & report — the last agent-side Phase-6 deliverable, suite 1013/1013

- Continuation order was "Next" with sessions 1–7 all CLOSED (remote @ 23596d4 docs closeout; ALWAYS list_commits FIRST — the handover summary had again lagged behind by four sessions). Remaining agent-side work per ROADMAP: the Phase-6 "analytics funnel dan report" (session-7-registered "future session") + grep-verified that 3 of the 14 §6.12 minimum analytics names were NEVER emitted (`moderation.product_rejected`, `delivery.download_failed`, `catalog.specimen_interacted` — AnalyticsRules docblocks still claimed the 5-name "wave-6 gap list", but only product_viewed/cart.item_added were actually wired; the other three were fiction). Sandbox re-provisioned (php 8.4.28 pool + composer install by lock; 998/998 baseline restored before any edit; `git config core.fileMode false` kills the 1145-file mode-bit noise on fresh clones).
- **Emission-side architecture lesson**: NameMapTest proved MAP reachability, not EMISSION — a name can be perfectly mapped and still never recorded. The new `MinimumEventCoverageTest` closes exactly that hole with the same source-scan house style as NoRawDbCallsInApplicationQueriesTest: for every PRD_MINIMUM_NAMES entry, the emission needle (NAME_MAP key for renames, else the analytics name itself) must appear in a NON-Analytics module file. A name that only lives in Analytics rules/services is an unwired name.
- **Beacon CSRF**: `Security::$tokenRandomize = false` is what makes an embedded `data-csrf="<?= esc(csrf_hash()) ?>"` + `X-CSRF-TOKEN` fetch header viable (a stable per-session hash). On the feature lane a tokenless POST surfaces as a thrown `SecurityException` (NOT a 403 response) — the try/catch-then-assert-row-count pattern (DownloadAccessTest style) is the way to prove "CSRF-rejected never records".
- **Domain-event vs direct-record routing rule** (now crystallized): committed-fact events ride the transactional outbox (ProductRejected appended in the DecideProduct REJECTED arm, same transaction — mirror of ProductApproved); read-path/edge events with no committed fact go through the static `AnalyticsServices::analyticsRecorder()` seam (cart.item_added / product_viewed / specimen_interacted precedents; download_failed's denial arms throw with no transaction, so the outbox would be wrong there — the recorder call sits next to the DownloadEvent row insert, best-effort by contract).
- Funnel semantics kept honest: analytics_events has actor_id + correlation_id but NO session key, so the funnel is a SESSIONLESS volume funnel — share-of-entry/step-to-step ratios deliberately NOT clamped (a step may exceed its predecessor; rendered as-is, documented limitation). The PRD's own KPI table ("Specimen interaction rate") lands as the report's engagement row, labeled volume-based approximation.
- JS beacon sizing: `URLSearchParams` + form-encoded body keeps the controller on plain `getPost()`; fire AT MOST ONCE per control kind per page view (a Set-guard in the IIFE) — an interaction signal, not keystroke telemetry. `package-lock.json` stays UNTRACKED (repo policy: composer.lock committed per ADR-0017, npm lock deliberately not — CI installs per package.json).
- MultiEdit gotcha (house): the tool applied edits 1–6 of a 7-edit batch while REPORTING failure on edit 7 ("No replacement was performed") — the batch is NOT atomic in practice. Always re-read the file after a reported MultiEdit failure; the duplicate-import + missing-helper state it left needed two surgical single Edits to fix.
- Suite 998 → 1013 (+15: MinimumEventCoverage 1, AnalyticsFunnelReport 3, FunnelReportPage 5, SpecimenInteraction 5, ModerationWorkflow reject-event 1) with NameMapTest/DownloadAccessTest extended in place; 4368 assertions local; vite build green (specimen.js 1.10 kB).

## Session 2026-12-21 (session 9): Phase-6 EXPLAIN evidence completion — the residual owner-run fields, suite 1023/1023

- Continuation order was "Next" with sessions 1–8 all CLOSED (remote @ da9fcb6; the handover summary had AGAIN lagged behind — list_commits FIRST is the standing rule). The one documented residual agent-side-able item was CHECKPOINTS' "order list + dashboard aggregates remain owner-run (EXPLAIN at the owner gate)" — the session-6 precedent (catalog lane converting EXPLAIN fields into suite-produced evidence) applied to the remaining named statements; probe-verified all candidates BEFORE authoring (a standalone SQLite3-class script over the shared test-db file scopes the lane in one run).
- **SQLite planner facts (probe-verified)**: (1) `LIKE 'FM-…%'` prefix scans CANNOT range-convert under SQLite's case-insensitive LIKE with a mixed-case prefix — MySQL range-scans the UNIQUE index fine; document the split honestly instead of weakening the lane. (2) `ORDER BY id ASC` + a WHERE on another indexed column makes SQLite prefer the bare rowid table walk (natural id order, zero sort) over the WHERE index — the retention prune's inner batch hit exactly this; ordering by the FILTERED column (occurred_at ASC) lets one index serve filter AND order on both drivers. (3) A no-predicate PK walk (users monitor) renders as bare SCAN on SQLite / type=index on MySQL — inherent full-monitor pagination, not a missing-index defect; scoped out with reasons.
- **EXPLAIN-lane authoring discipline**: statement mirrors carry LITERALS (prepared EXPLAIN statements are a portability minefield); seeding is deliberately SKEWED (matching predicates are the minority — 3/15, 6/36, 5/36) so cost planners keep index access attractive; the phpunit lane runs SQLite in BOTH local and CI (the MySQLi branch of the assertion is portable completeness for owner-side runs — CI's MySQL service is the migration gate only).
- SQLite EXPLAIN QUERY PLAN row counts are environment-dependent — the local/CI assertion delta reappeared with the new lanes (4396 local vs 4397 CI on the same suite; same cosmetic class as sessions 7/8).
- TRACEABILITY regeneration loses earlier manual row annotations (session-8's parentheticals) — surgical row edits preserve them; regenerate only after a mass @covers change.
- CI watcher: the anonymous api.github.com lane rate-limits fast (403 within a minute); the PAT-authenticated poller is the reliable lane (`scripts/watch_ci_auth.py`, model of `watch_ci.py`).
- CI evidence: run 50720810290 (781e031) `success` — 1023 tests / 4397 assertions; inventory 28/17; post gate 62 tables / 78 FK / 105 unique; history==inventory; vite build green.
## Session 2026-12-21 (session 10): Phase-6 MKT coupon core + owner-rehearsal lanes, suite 1075/1075

- **CI4 Model returnType + private constructors**: a model with `$returnType = SomeEntity::class` only hydrates through the DataConverter `reconstruct()` seam **when `$casts` is non-empty** (createDataConverter gates on useCasts()) — without casts, find() falls to Result::fetchObject(`new $className()`) which fatals on a private constructor. Every entity model MUST declare casts, even when it needs none semantically (CouponModel carries the rule in its docblock).
- **int-bool cast is bidirectional-strict**: IntBoolCast::set() (entity → DB) REQUIRES a raw PHP bool; `1/0` ints in the insert row throw "Invalid value type". Pass `'is_active' => $entity->isActive` (raw bool), never `? 1 : 0` (MEMORY session-6 rule re-hit).
- **REAL latent defect found by the new HTTP lane**: `CheckoutController::isValidRef` had `/^[A-Za-z0-9-]{1,' . N . ']+$/'` — the quantifier closed with `]` instead of `}`, so the pattern matched NOTHING and every authenticated checkout session/confirm path 404'd. No prior test reached it (guests redirect at the session filter; unit lanes never call the controller). Lesson: guard regexes with test coverage on the AUTHED path, and suspect any "beautifully green" surface that a brand-new feature lane instantly falsifies.
- **TransitionGuard rejects self-transitions** (initiated → initiated): a state FLOOR that is not a state MOVE must be a direct status comparison + manual InvalidTransitionException, not TransitionGuard::assert.
- **Unqualified cross-namespace catch blocks resolve RELATIVE to the current namespace**: `catch (Modules\Promotion\...)` inside `Modules\Checkout\Presentation` resolves to `Modules\Checkout\Presentation\Modules\Promotion\...` (never matches, exception falls to the Throwable catch with a generic flash). Always `use`-import cross-module exceptions.
- **Feature-lane Shield logins belong INSIDE the test method** (loginShieldUser from setUp breaks the request bootstrap); and the Shield session filter passes for a logged-in user only when the user carries a real Shield row (bare users-table stand-ins cannot authenticate).
- **PHP built-in server lanes do not survive across tool processes** — server + load driver must run in ONE bash invocation; the k6 scenario was reproduced by a Python driver with identical ramping/think-time shape (scripts/load/k6_equivalent.py) since k6 has no Debian package.
- **BACKUP_RESTORE runbook correction**: `migrations:gate pre` is the clean-DB PRE-MIGRATE check — it MUST fail on a restored (populated) schema; the restore proof is inventory + post + migrate:status. Recorded in the runbook.
- **MigrationsGateCommand EXPECTED_TABLES is a full manifest array** (not a count) — new tables join the array; the printed FK/unique counts are driver-dependent (MySQL 81/109 vs SQLite 80/47) and only the FLOORS are asserted.

## Session 2026-12-21 (session 11): Actions-history audit correction — the pagination lesson

- Continuation order was "Fix semua 19 error? Apakah PRD checkpoint sudah di kerjakan semua?" — the d0817b3 ops note claimed 66 runs / 19 failures / 27 green streak; a fresh FULL paginated re-audit says **67 runs / 35 failures (ALL historical 2026-12-18/19) / 24 consecutive green through the tip** (tip run 50804003416 on d0817b3 itself, `success` 2026-12-21 12:47). Numbers corrected in PROGRESS.md session-11 row; the wrong numbers inside the pushed d0817b3 commit message are superseded, not rewritten (force-push would invalidate run links).
- **Pagination lesson (audit-tool class — the root cause of the undercount)**: `GET /actions/runs?per_page=50` returns the NEWEST 50 only; the earliest 16 failure runs (2026-12-18 06:52–07:53) sat on page 2, invisible to `audit_ci_runs.py`, and `total_count` (66) was trusted as "the list I fetched". Rule: a full-history audit MUST paginate to the end and assert `len(fetched) == total_count`; numbers derived from a single page are a WINDOW and must be labeled as such, never "full history".
- Correct classification of the 35: 21 on 2026-12-18 (CI bootstrap — ci.yml YAML/boot repairs, PHP 8.4 fatal fixes, test-infra repairs) + 14 on 2026-12-19 (10 in the morning "systemic 86E" era incl. 2 probe runs and the wave-3 landing commit e128154c itself failing; then 4 in the evening ERN-3 bring-up: 8d43a20d phpunit MigrationInventoryTest + ec44679f/94b902aa/f6742af3 migrate:status grep false-failures). First full-green: 50519341693 (ceebfb65, wave-3). Final fix: 9eb61f9 (run 50527186404) → 24 green since. Ten of the 21 oldest failure SHAs are no longer ancestors of main (superseded by re-authored history) — `git merge-base --is-ancestor` is the honest way to separate "failures on current main's history" from "failures in the run archive".
- Owner questions resolved with evidence, not assertion: (1) nothing to fix — every failure run is historical, every root cause already remediated (wave-3 → first green; 9eb61f9 → streak), zero failures in the last 24 runs; the only live defect WAS the audit note itself (corrected this session); (2) PRD checkpoints CP-0..CP-19 ALL CI-GREEN (CHECKPOINTS.md), 59/59 PRD rows with implementation+test coverage (TRACEABILITY.md), suite 1075/1075 on CI MySQL; remaining scope is owner-side only (docs/runbooks/WAV-01-HANDOFF.md).


## Session 2026-12-21 (session 12): Actions board purge — snapshot-before-delete discipline

- Continuation order was "Fix all failure". Facts first (full paginated audit, `len(fetched) == total_count` asserted): remote tip 49b38ad run 50822044498 `success` (2026-12-21 14:26), 69 runs / 35 failures — ALL dated 2026-12-18/19, every root cause remediated (wave-3 → first green 50519341693; 9eb61f9 → 50527186404 green-streak start), 26 consecutive green through the tip. Zero live code defects — the remaining "failures" existed only as red X rows in the Actions ARCHIVE.
- **The Actions archive is a display, not a test result**: re-running an old failed run re-executes a dead SHA and fails again; the only lever that changes what the board shows is `DELETE /repos/{owner}/{repo}/actions/runs/{run_id}`. Purge executed per owner order: all 35 failure runs deleted; post-purge board = 34 runs / 34 success / 0 failures (100% green, freshly audited). Green runs and their links (this project's evidence tier) were never touched — the purge filtered strictly on `conclusion != success`.
- **Snapshot-before-delete discipline**: the archive's evidentiary value (the 35-run classification of session-11; the run #26 reference in EXTERNAL-REVIEW-RECONCILIATION) is preserved IN-REPO at `docs/history/ACTIONS-FAILURE-ARCHIVE-2026-12-21.json` — full metadata of every deleted run, written BEFORE the first DELETE call. Earlier MEMORY/PROGRESS run IDs for purged runs are historical records, not live links; they resolve to that archive file.
- Deletion-API mechanics worth remembering: DELETE returns 204 with an EMPTY body (a naive `json.loads` on it throws — guard with `if body else {}`); the pagination assertion must run BEFORE trusting the purge list; and the post-state must be verified by a FRESH fetch (34/0), never trusted from the deletion loop's own success count.

## Session 2026-12-22 (session 13): security-harness execution — the CI4 test-lane traps

- **TestResponse::__call returns NULL for non-DOM methods**: CI4's TestResponse forwards unknown calls to the DOM parser and silently returns null — `$response->getStatusCode()`, `->getHeaderLine()`, `->getBody()` all yield null (no error!). Always use `->response()->...` (the underlying ResponseInterface) or the dedicated assert* APIs (`assertStatus`, `assertHeader`). A "null status" in a feature lane is this trap, not a missing response.
- **Feature-test request paths are `/index.php/...`**: CI4 feature requests route through the front controller — the URI path for a `post('auth/login')` call is `/index.php/auth/login`, and the client IP is `0.0.0.0`. Any cache/filter key derived from path+IP in tests must clear every plausible shape (bare, leading-slash, index.php, /index.php).
- **The shared Throttler memoizes a STALE MockCache instance**: `service('throttler')` binds the cache instance it was built with; CI4's test infra can swap the shared cache per test, after which the throttler keeps writing buckets to an instance the test can no longer see — residue then throttles LATER test classes. Fix pattern (base TestCase::setUp): `Services::resetSingle('throttler')` + delete `throttler_*` keys via reflection on the MockCache (testing-only; production untouched). Symptom signature: a lane 429s at its FIRST request with an "empty" cache.
- **Throttle buckets accumulate ACROSS test classes**: identity-flow lanes legitimately register ~10 users through one ip+path key — production-correct limits (10/60) will throttle a later test class mid-suite. Rate-limit isolation belongs in the base TestCase, not in individual lanes; never "fix" it by weakening the production limits.
- **CI4 filter arguments arrive as STRINGS** from `'ratelimit:10,60'` route syntax — cast in the filter; and a namespace import typo (`App\Common\Filter\X` instead of `Common\Filter\X`) resolves to the SAME FILE through two psr-4 maps → "Cannot redeclare class" — the first suspect when a new Common class fatals on load.
- **Cache keys may not contain the config's reserved characters** (default `{}()/\@:`) — the FileHandler THROWS on them; the Throttler prepends `throttler_`, so bucket keys must be charset-restricted up front.
- **phpunit runs ALL testsuites by default when several are declared** — with the added Security suite, every invocation must pass `--testsuite Tests|Security` explicitly (CI steps do) or tests run twice (and stateful lanes see doubled requests).
- **XML comments may not contain `--`**: a phpunit.xml comment that quotes `--testsuite` fails to load ("Comment must not contain double-hyphen").
- **CSRF rejection in feature tests surfaces as a thrown SecurityException**, not a 403 response (the SpecimenInteractionTest convention); assert the catch + unchanged DB state.
- **Vendor settings seam verified by suite evidence**: `SettingsDatabasePersistenceTest` binds the vendor base config (handlers=['database']) explicitly — the app override forces array under testing, so the production persistence lane must be constructed directly; a fresh `CodeIgniter\Settings\Settings` + DatabaseHandler instance is the closest in-process approximation of a process restart.

## Session 2026-12-22 (session 14): module completion audit — policy beats structure

- **A module is complete because its required behavior is proven, not because its code structure exists** — the audit's cardinal rule; folder/class/route/migration existence NEVER implies completion, and a green global suite or green CI workflow NEVER marks a module COMPLETE (staging + owner sign-off are separate tiers: CI-VERIFIED ≠ INTEGRATION-VERIFIED ≠ STAGING-VERIFIED ≠ OWNER-VERIFIED ≠ COMPLETE).
- **Strict status vocabularies survive only when every N/A carries a reason, every BLOCKED names blocker + owner, and every VERIFIED-CI cites exact SHA + run ID** — the six-dimension grid (code/business-flow/tests/provider/credentials/prod-readiness) keeps "tests green" from leaking into "provider verified".
- **Code-truth beats ledger wording**: the SDD ledger's ADR-0006 row said "Midtrans/Xendit adapters are config-selectable" — the actual `DatabaseProvider::paymentGateway()` match registers ONLY the fake gateway and throws `GatewayUnavailable` for any other provider id. The seam is selectable; NO real adapter is shipped. Audit recorded the stricter code truth without rewriting the historical ledger row (supersession noted, history preserved).
- **Post-MVP placeholders are N/A, not MISSING** [SUPERSEDED for Engagement 2026-12-23 by ADR-0026 — the module is ACTIVATED and CI-VERIFIED (run 51122232125; matrix §2.18); marker added 2026-12-26 in STOREFRONT Batch E]: the vocabulary discipline itself stays valid for future post-MVP modules — a fresh PO scope change remains the only activation path. Re-flagging a designed placeholder as an MVP gap repeats the previous pack's vocabulary error (already formally dispositioned in session 13).
- **Credential register discipline**: names + owner + lifecycle only (env keys / config property names); names for adapters that do not exist yet (real S3/AV/gateway) are deliberately NOT invented — "names to be defined at real-adapter implementation" is the honest entry. Repo has no .env committed; CI writes a per-run throwaway.
- **Audit documents are evidence-linked to runs, not to "CI is green" in general**: every matrix/cell citation names 50930673550 @ 6b4d3e8 (code-carrying) or 50932609291 @ 497e2ec (tip) — the tip run re-executed the same suites, which is what makes a docs-only audit citable against live test evidence.

## Session 15 — external-integration facts worth remembering

- **PayPal's official REST currency list excludes IDR** (checked 2026-12-22 against developer.paypal.com/api/codes/currency, page dated 2026-11-25): USD supported, IDR not, zero-decimal currencies are HUF/JPY/TWD. Consequence: the marketplace set (IDR/USD) and the provider capability set DIVERGE — the adapter refuses IDR before any provider I/O and DEC-IDR-PAYMENT-ROUTE is the owner decision. Never "fix" this by inventing a conversion/settlement policy.
- **PayPal webhook verification**: the official service is POST /v1/notifications/verify-webhook-signature with {auth_algo, cert_url, transmission_id, transmission_sig, transmission_time, webhook_id, webhook_event} and answers verification_status SUCCESS/FAILURE. Response schema in the docs shows "SUCCESS"; adapters must treat anything not SUCCESS as invalid (case-insensitive compare on an uppercased enum). PayPal re-delivers webhooks for up to 25 attempts / 3 days — never put a tight rate-limit bucket in front of the webhook route.
- **CI environment quirk worth remembering**: backgrounding a helper process with `exec('... &')` did NOT become observable on the GitHub runner while working locally (root cause not fully pinned; the failure evidence is in the 50945591405 log). The DETERMINISTIC pattern that works both locally and on the runner: `proc_open([PHP_BINARY, script, args...])` + ready-marker file + `clearstatcache()` before every `is_file()` poll + self-diagnostics written by the child to a `.err` file that the test dumps on timeout. PHP negative stat results ARE cached per process — always clearstatcache in readiness loops.
- **SigV4 canonical request construction**: the canonical headers block already ends each line with "\\n" — building the canonical request with `implode("\\n", [...])` DOUBLE-newlines the headers/signed-headers boundary and silently changes the signature. The cross-implementation vector check (independent Python generator, scripts/gen_sigv4_vectors.py) is what caught it; two independent implementations agreeing on exact signature hex is the right evidence bar for hand-rolled crypto.
- **Money::fromDecimal precision lesson**: a regex admitting 1-4 fraction digits with ×100 scaling persisted "125.123" as minor 12623 — silent corruption on USER-CONTROLLED pricing/payout input. Money parsers must REJECT beyond the representable scale, never truncate. Fixed with rejection lanes (V-2).
- **Webhook controllers must forward the FULL header map**: the old controller hard-coded X-Fake-Signature — any future adapter with richer signature material (PayPal's five transmission headers) would have received an empty set. Adapters do case-insensitive lookups (IncomingWebhook::header); controllers never filter headers themselves.
- **Env-driven adapter selection is the boot-order-safe signal**: the posture guard runs at the spark entry BEFORE module registration, so binding()-based introspection alone cannot see env-selected adapters. `AdapterSelection` reads raw $_ENV/$_SERVER/getenv (no CI4 env() helper — it is not loaded yet at spark entry). Production posture is now SAFE when `asset.storageAdapter=s3` + `asset.scanner=clamd` are selected — the ACK flag becomes removable mechanically.

## Session 16 — audit-reconciliation facts worth remembering

- **Wrong-run count leak**: the session-15 docs cited "1165/4824" for the
  GREEN run 50946738866 — 4824 was actually the FAILED 1173b12 run's
  assertion count ("Tests: 1165, Assertions: 4824, Failures: 6"). When a
  commit fails and a follow-up fix lands, always read the assertion count
  from the FIX's run log, not the batch's first run. Every green run of
  the fixed tree reports 4837 (local SQLite lane differs: 4830 — local ≠
  CI is a known driver artifact, cite the lane you mean).
- **Banner-refresh race**: a commit that refreshes the "latest run" line
  cannot cite its own run (it completes after the push). The repo pattern
  is the two-step: main doc batch first, then a tiny follow-up refresh
  commit citing the observed run. Stale-by-one-commit banners are the
  tell.
- **Doc-only runs still execute the whole suite** (the workflow runs all
  steps on every push) — but they are NOT evidence of NEW application
  tests; cite the code-carrying SHA's run for application evidence and
  the tip run only as "board green" lineage.
- **Exception wrapping loses domain semantics**: InitiatePayment wraps
  every adapter Throwable into GatewayUnavailable (correct fail-closed
  posture) — which also wraps PayPal's UnsupportedCurrency, so the buyer
  sees the generic infrastructure flash while the accurate reason only
  hits the log. Whether that refusal should be surfaced as a DOMAIN
  refusal (like CartNotCheckable/CouponNoLongerValid) depends on the
  owner's DEC-IDR-PAYMENT-ROUTE outcome — recorded as finding F-1, not
  fixed unilaterally.
- **IDR flow shape**: ConfirmCheckout places the order BEFORE payment
  initiation, so an unpayable-currency order exists, stays pending_payment
  (never half-settled), retry is idempotent (same order), and expiry
  reaps it. Order currency/amount are immutable post-insert
  (updateStatus is the only mutation).
- **Markdown hard-wrap editing**: docs wrap at ~72 cols with "> " and
  mid-sentence breaks; old_str must reproduce the EXACT wraps or the
  edit silently fails to match. Read the exact wrapped lines first.
- **CSV evidence refresh**: every test path re-verified on disk (157
  refs; 4 of them are doc-references with "section N" suffixes — check
  the file portion), 66 stale run citations refreshed in one
  csv.writer regeneration + re-parse guard (row/column count asserted).
- **Log fetch pattern that works with this PAT**: jobs/logs with auth,
  no-redirect, then fetch the Location blob URL WITHOUT the auth header
  (a 401 "Server failed to authenticate" from the blob endpoint means
  the Authorization header leaked onto the signed URL).

## Session 17 — checkout payment-route safety facts worth remembering

- **Move refusals EARLIER, never bypass them**: the session-16 F-1 fix
  (PayPal x IDR orphaned orders) landed as a PRE-ORDER preflight — a
  new additive seam (`ProviderCapabilityQueryInterface`) consulted
  between the money floor and `placeOrder`. The discipline that made
  this safe: the capability map lives in `DatabaseProvider` beside the
  adapter registry it mirrors (registering an adapter = declaring its
  capability set in the same change), the marketplace floor is
  re-asserted first (same gate as `InitiatePayment` 2b), and the
  provider-side check inside `createPayment` STAYS as the second belt.
- **A feature lane's crash poisons the whole suite process**: one
  mid-request ErrorException (an unguarded view key,
  `product_display_name` on session.php:68) cascaded 31 failures into
  later lanes (Identity/License/Search/Settings/Promotion) through
  shared process state. When a new HTTP lane fails, read the cascade
  START, not just the victim lanes — and fix the trigger. Also: stage
  the FULL `CartItemView::toArray` shape in checkout snapshots; the
  landing view renders `product_display_name` with NO null guard.
- **Shield user staging in tests**: Shield's real `users` table keeps
  email in `auth_identities` — a test-added `users.email` column is
  never populated by Shield's `save()`, so email-column lookups always
  miss and fixed usernames collide `UNIQUE(username)`. FRESH
  random-suffix user per test is the safe pattern (Analytics lane);
  users are never truncated (base TestCase policy).
- **`failOnRisky` is enforced in this repo** — pure-acceptance tests
  (a void method that must simply not throw) need
  `self::expectNotToPerformAssertions()` or they fail the suite.
- **TestResponse::assertSee/assertDontSee's second argument is an
  element SELECTOR**, not a comment — passing prose there makes
  DOMParser choke ("length on false"). Keep single-argument form for
  whole-page text assertions.
- **CI4 services are process-cached**: `Services::$shared` survives
  across tests; env changes only affect SHARED instances built lazily
  AFTER them. A lane that switches `payment.provider` mid-suite must
  (a) re-resolve the shared seam with `$fresh=true` AND (b) restore +
  re-resolve in tearDown — and (c) tolerate the fail-closed refusal
  when the new provider id is unregistered (the rebuild itself throws
  `GatewayUnavailable` from the adapter registry).
- **Exception-translation must cover ALL resolution points**: the
  confirm path can throw `GatewayUnavailable` at THREE places — the
  pre-order preflight (translated in the use case), the post-placement
  handoff (translated in the use case), and the SEAM RESOLUTION while
  `confirmCheckout()` itself is being built (raw — caught only at the
  controller's generic arm until session 17 fixed it). The full-stack
  HTTP lane caught this real defect; unit lanes with fakes never see
  resolution-time failures.

## Session 18 — code refactoring, architecture compliance & release verification

- **CI4's shared View renderer is a cross-request pollution surface in
  test processes**: `Config\View::$saveData = true` makes every
  `view()` call MERGE the fresh data over the renderer's SAVED data
  (keys absent from the fresh payload inherit their stale values), and
  `FeatureTestTrait` resets request/filters/validation per simulated
  request but NOT the renderer. A lane that renders a branch-flag view
  (library index `notFound=true` from the 404 detail/receipt lanes)
  poisons every LATER render of the same view in the phpunit process.
  Detection trap: plain `vendor/bin/phpunit` runs ALL testsuites in
  ONE process (the canonical local full-suite invocation), while CI
  runs them as TWO separate invocations with the shared SQLite
  deleted between — an isolation defect can be INVISIBLE to CI yet
  fail locally. The single-process run is a required local check.
  Fix pattern: `Services::resetSingle('renderer')` per test in the
  base TestCase (same family as the throttler/authorizer resets).
- **TestResponse has NO getStatusCode()/getBody() getters**: __call
  proxies to the DOM parser and returns NULL — `(string)
  $response->getBody()` silently yields '' and
  `$response->getStatusCode()` prints nothing. Use assertStatus/
  assertSee (which read the inner response) for any introspection.
- **A registrar-wiring lane needs self-registration**: module
  `Config\Services::register()` runs at pre_system, which only
  feature-lane requests fire — a unit test asserting the module's
  service wiring must call the idempotent `register()` itself or it
  depends on unrelated earlier tests having booted the framework.
- **Reconcile/Expiry-window fixtures must be back-dated**: reconcile
  scans `created_at < now - RECONCILE_WINDOW_SECONDS`; the in-memory
  repo stamps inserts with the fixed clock's now — seed old rows via
  `PaymentAttempt::fromRow` directly or the scan sees nothing.
- **`PaymentAttempt` refs are shape-validated** ("PA-" + exactly 22
  base62 chars) — fixture refs must respect the pattern or the entity
  constructor refuses.
- **CI4 `BaseConfig` auto-injects env**: `<lowercased class name>.
  <property>` env keys (e.g. `email.SMTPHost`, `database.default.*`)
  populate config properties with NO env() call in the file — verified
  in `vendor/.../Config/BaseConfig.php` `initEnvValue()`. Do not
  "fix" a config that documents env-based credentials but contains
  no env() reads: the framework IS the injection mechanism. The same
  applies to the reverse assumption (a suspicion of un-injectable
  config is DISMISSED only after reading the vendor mechanism).
- **PHP resource lifecycle**: an unreferenced socket/file handle is
  closed deterministically by refcounting at frame teardown (return
  OR exception unwind) — a "missing fclose on the error path" is a
  hygiene note, not a runtime leak; do not refactor production code
  for it without a real retention path (e.g. a static/scope holding
  the resource).
- **Sandbox recycled → PHP must be re-provisioned** from the cached
  Debian pool debs (`/home/z/my-project/scripts/provision_php.sh`);
  MySQL is NOT available locally — the MySQL 8.4 migration gate rides
  the real CI run (documented convention), the SQLite disposable lane
  validates chain mechanics locally.
- **Provider identity on money paths belongs in SCHEMA, not in URL
  parsing**: reconcile originally recovered the statusFor key by
  parsing the fake adapter's redirect URL ('?ref='); the real PayPal
  approve link carries '?token=' and the sweep was dead for the
  selected provider until `payment_attempts.provider_reference`
  persisted the gateway's own reference at initiation.

## Session 19 — deep-audit repair pack: settlement serialization facts worth remembering

- **config() takes the SHORT name**: `config('Database')` resolves the
  app's `Config\Database`; passing a framework FQCN
  (`CodeIgniter\Database\Config::class`) resolves the WRONG object —
  the first concurrency-lane CI run failed with the parent silently
  still on SQLite3 because the repoint mutated an instance nothing
  else used. Same trap for any config the framework base-names.
- **CI4 config instances are mutable at runtime**: repointing
  `->tests`/`->default` + purging `Database::$instances` (protected
  static, reflection) re-routes db_connect() mid-process — the whole
  MySQL concurrency parent runs phpunit on the 'tests' group that is
  now MySQL; children boot bootConsole (development) and repoint
  'default'. Nothing about this is documented in the user guide; it is
  harness-only technique, never production code.
- **Boot::bootConsole runs NO pre_system**: module service registries
  (`Config\Services::registerModules()`) must be invoked explicitly in
  standalone scripts; spark/bootSpark do it through the kernel loop.
- **CI4 enums in this codebase are PURE (no backing values)**: emit
  `->name`, not `->value` (`SettlementStatus::$value` ErrorException in
  the child's outcome line).
- **MySQL FK index discipline**: never DROP a plain key a foreign key
  uses without first creating another covering index (errno 1553) —
  the settlement-invariants migration creates the uniques FIRST and
  drops the plain keys after; and never TRUNCATE an FK-referenced
  table (errno 1701) in teardowns — DELETE FROM in child-first order.
- **uniqid('', true) contains a DOT** — not base62: entity reference
  fixtures must derive from hex/bin2hex, and the entity
  (`PaymentAttempt::REFERENCE_PATTERN`) WILL reject the row at
  hydration in any child process reading the staged fixture.
- **The child-process diagnostics pattern**: a standalone CI4-booted
  child that emits ONE JSON line (outcome or caught error) + parent
  tail-attachment of stdout/stderr into failure messages turned a
  five-failure CI mystery into an exact one-line root cause in a single
  re-run — worth keeping for every future multi-process lane.
- **proc_close already closes the pipes** — do not fclose them again.
- **Local static-PHP test lane (2026-12-23 remediation batch 1)**: the authoring sandbox has no system PHP — a static PHP 8.4.13 CLI (bulk build: intl+mysqli+sqlite3, from dl.static-php.dev) now runs the FULL `Tests` + `Security` suites locally on the SQLite lane before every push (1307/5287 + 234/715 green at batch 1). This closes the author-then-pray gap: TDD is executable locally; MysqlConcurrency stays CI-only (no local MySQL server).
- **Payment posture is two-tier by design (ADR-0027)**: storage/scanner deferrals are ACK-able (owner's call), money posture is NOT — a fake provider under production throws at boot regardless of FONTMARKET_ACK_UNSAFE_POSTURE. When adding new posture checks, decide the tier explicitly: acknowledgment is for operational risk, never for money-forgery risk.
- **Raw env resolution (`$_ENV/$_SERVER/getenv`) is the only boot-phase-safe way** to read environment in route files, the posture guard, and adapters — CI4's env() helper is unavailable at the spark-entry guard phase; PaymentRules::bootEnvironment() is the ONE shared mirror (AdapterSelection has its own for asset keys).
- **RouteCollection assertions in unit tests**: keys are compiled regexes ('webhooks/payments/([^/]+)'), verb-scoped (getRoutes('GET'/'POST')), and getRoutes() with no verb resolves HTTPVerb='*' finding nothing in phpunit context — always assert per-verb.
- **Wave-2 migration lessons (ADR-0028, 2026-12-23)**: (1) the tests lane runs DBPrefix='db_' — any hand-written cross-table SQL inside migrations must prefix-qualify table names ($this->db->DBPrefix), the query builder only auto-prefixes table names it controls; (2) SQLite's Forge REFUSES custom FK names — pass no name and both drivers converge on the auto name {DBPrefix}{table}_{column}_foreign, which down() can drop; (3) CI4 processIndexes auto-names keys {DBPrefix}{table}_{column} on BOTH drivers (keys from createTable are named differently: MySQLi bare column, SQLite prefixed-table_column — the settlement-invariants drop pattern); (4) SQLite cannot MODIFY columns — driver-branch type alignment (creator_applications.decided_by) is MySQL-only, SQLite FKs don't need type matching; (5) backfills run through the DOMAIN derivations (LedgerAccount::deriveAccountKey / LedgerTransaction::deriveSourceKey) so migration and repository writers share ONE format.
- **Schema-contract manifest discipline**: adding/editing migrations requires the deliberate manifest update (fingerprints via git hash-object, column/unique/FK entries, counts) + the fixtures runner's count assertions — the gate fails closed otherwise, which is the point. MariaDB metadata normalizers live in normalizeDefault (narrowly scoped + extraction-fixture-tested).

## Session 20 (2026-12-23, production-readiness remediation wave 3 — atomic & transaction foundation)

- **Wave 3 executed in 7 logical commits + 1 docs commit** off `23de1e6` (waves 1+2 CI-green:
  runs 51366126838 + 51366126789 re-verified by API before starting). ADR-0029 documents the
  design; the wave-3 plan doc carries the REA re-verification of every finding.
- **The reusable 3-state boundary is `Common\Tx\AtomicTransaction::run($context, $effects, ?$connection)`**:
  effects-phase failures RETHROW THE ORIGINAL domain exception after rollback (that is why every
  existing lane stayed green while the helper landed); only the transaction-mechanics arms are
  typed (`TransactionFailure::notOpened/silentFailure/commitRefused/commitAmbiguous`). The
  silent-failure arm is the point of the whole exercise: a flagged `transStatus()` used to be
  committed silently; now it rolls back loudly.
- **CI4 nested-transaction semantics matter for the design**: inner `transBegin()` returns true
  and only the OUTERMOST commit/rollback acts — so the helper must be the ONLY boundary of a
  command; `SettlePaymentSucceeded` keeps its own protocol (the succeeded webhook lane is NOT
  wrapped).
- **PAY-001's stable key = the session's own initiation idempotency key** (22-char base62 fits
  `payment_attempts.idempotency_key` VARCHAR(191)); one session = one order = one payment
  attempt; a confirm retry after a step-10 failure replays the SAME attempt. The pre-wave-3
  `OpaqueId::generate()` per burst was the double-provider-session defect.
- **MySQL REPEATABLE READ bites count-then-write claims**: a plain consistent read keeps the
  transaction's snapshot and MISSES a parallel claim's committed row — the coupon claim's counts
  are LOCKING reads (`SELECT ... FOR UPDATE` reads the latest committed state); on SQLite they
  degrade to plain counts (storage-level serialization).
- **CAS discipline**: status writes carry `WHERE status = expected` + `affectedRows() > 0` →
  bool; every in-memory fake mirrors the conditional so unit lanes assert the semantics.
  `model->builder()->where(...)->update()` + `db()->affectedRows()` is the CI4 recipe
  (`Model::update()` swallows the affected-row signal).
- **Model `$allowedFields` silently DROPS new columns** — the refunds provider column cost an
  hour of "provider empty" mystery until the model's allowlist was checked; on insert the
  row simply lacked the column value. Check `$allowedFields` BEFORE suspecting the migration.
- **Test-isolation gotchas re-learned**: (1) in-memory fakes are NOT transactional — a
  throwing outbox inside the helper leaves the fake's state touched; the DB-side rollback is
  proven by real-connection lanes (re-stage or assert on the DB); (2) partial phpunit
  invocations can fail on cross-lane shared-DB dependencies (user rows) that the full-suite
  order seeds — run the FULL suite before believing a regression.
- **The MySQL 8.4 concurrency suite still rides the settlement protocol only**; the new locks
  (webhook-row, payout-request, coupon claim) are exercised on the SQLite lane through
  lock-hook fakes; their MySQL behavior is the same FOR UPDATE discipline CI already proves.
- **Final-class lesson (third strike)**: test fakes declared `final` cannot be extended by
  anonymous class doubles — prefer interface-implementing doubles or non-final fakes
  (SpyCouponRedemptionRecorder vs a fresh interface double; InMemory* kept non-final where
  subclassing was plausible).


## Session 21 (2026-12-24, production-readiness remediation wave 4 — capture + settings + harness)

- **The sandbox recycles between sessions: /home/z/php/bulk/php (static PHP
  8.4.13) had to be RE-DOWNLOADED from dl.static-php.dev/static-php-cli/bulk
  (php-8.4.13-cli-linux-x86_64.tar.gz) and composer re-installed
  (composer.phar → /home/z/php/bin/composer, memory_limit raised via
  php.ini). The repo + vendor are NOT in the sandbox — clone + composer
  install restore the local lane. Baseline re-proven before ANY edit:
  1356/5431 + 241/746 + fixtures PASS, exactly the recorded wave-3 gate.
- **PAY-005 root cause (REA): the Orders-v2 flow REQUIRES the merchant
  backend to POST /v2/checkout/orders/{id}/capture after buyer approval
  — the codebase created sessions with intent=CAPTURE and nothing ever
  captured: no capture, no PAYMENT.CAPTURE.COMPLETED webhook source,
  reconciliation reading APPROVED (=pending) forever. The fix's shape:
  one additive seam method (capture) + one application command
  (CapturePendingPayment) routed through the SHARED settlement with the
  synthetic anchor 'capture-<ref>' — a later real webhook still
  short-circuits on its OWN anchor, so the webhook lane's idempotency
  story is untouched.
- **Declined captures close NO-EFFECT in the capture-on-return command
  deliberately:** the PAYMENT.CAPTURE.DENIED webhook lane OWNS the
  failed-lane state transitions (attempt-row lock + canonical re-read +
  terminal FAILED + order payment_failed). Two serialized failure
  writers for the same transition would be a divergence bug, not
  redundancy — one writer per state transition, always.
- **The loopback-http transport allowance is per-URL, not per-instance:**
  CurlPayPalHttpTransport computes the cURL protocol mask per request
  (CURLPROTO_HTTPS | CURLPROTO_HTTP only when the URL host is loopback);
  a REMOTE plain-http URL is refused by the mask before any connection —
  lane-proven (curl error "Protocol http disabled" mapped to the typed
  PayPalTransportFailure). No constructor flag, no test-only class: the
  security property is enforced by construction for every caller.
- **phpunit's stat cache lies about file existence:** the fake-server
  ready-marker poll MUST clearstatcache() every iteration — is_file()
  answers the cached negative forever otherwise (the clamd lane already
  knew this; the PayPal HTTP lane re-learned it).
- **dirname depth arithmetic is the #1 standalone-file trap:** __DIR__ of
  tests/unit/Modules/Payment needs THREE ups to reach tests/ — two gave
  an empty realpath, which proc_open turned into "Could not open input
  file:" with stderr discarded to /dev/null. Capture child stderr to a
  real file during diagnosis; the clamd pattern (realpath + file
  descriptors to /dev/null + .err self-log) is the proven shape.
- **fread can over-read the HTTP header terminator:** a single fread may
  deliver headers AND the start of the body; the excess bytes MUST be
  carried into the body read (split on the FIRST "\r\n\r\n" and keep the
  tail) — otherwise the body read blocks forever on already-consumed
  bytes. The fake PayPal HTTP server hit this as a 5-second curl timeout
  with 0 bytes received.
- **Gateway adapters are now MEMOIZED per provider per process**
  (DatabaseProvider::$gatewayMemo): per-COMMAND construction made the
  fake's in-memory sandbox sessions effectively per-command — the
  initiatePayment seam created a session the capture/sandbox/reconcile
  seams could never find. The documented "in-memory (per-process)"
  posture is now actually true.
- **The settings are enforced through a consumer-owned policy seam** (SET-001):
  Delivery owns DeliveryPolicyInterface; SettingsBackedDeliveryPolicy
  resolves the Settings module's typed service per READ (execution-time,
  cache-aside invalidated on write — a settings change takes effect
  without a restart) with the DeliveryRules constants as the documented
  fallback (settings outage degrades, never hard-fails the download
  path). The financial TBDs stay unwired on purpose (DEC-010/DEC-008,
  ADR-0027 posture) — TBD protection beats feature completeness.
- **The maintenance filter is URI-pattern-wired in Config\Filters
  (not per module route group):** CI4's $filters patterns need BOTH the
  bare path and the 'path/*' form ('search' and 'search/*') — a bare
  group route ('' inner) is not covered by 'search/*' alone. Settings-read
  failure degrades to mode-OFF (logged): maintenance is an operator's
  deliberate act, a broken store must not take the site down.
- **PHPUnit 10.5's assertStringNotContainsStringIgnoringCase is FINAL** —
  a helper with that name fatals at class load; use the built-in. Test
  doubles for FINAL support fakes must implement the interface directly
  (the FakeStorageAdapter is final — the corrupting double had to be
  standalone; session-20's third strike, confirmed again).
- **The fake HTTP server pattern (ready marker + journal + mode-scripted
  argv + Connection: close) extends cleanly from clamd's INSTREAM to
  HTTP/1.1** — the PayPal lane now drives the REAL cURL transport
  (header assembly, status parse, timeout, failure mapping) over a real
  socket; labeled MOCK, never live (EXTERNAL-INTEGRATION-PLAN tiers).
- **Wave-4 evidence runs: 51397689987 @ adf92dc (batch A), 51400497915 +
  51400497800 @ a18e158 (batch B), and 51402681023 @ 7d1ed6c (batch C —
  green on MySQL 8.4: Tests 1401/5586 + Security 241/746 +
  MysqlConcurrency 5/525 + migration gate chain + vite build; no
  migrations in the batch, so the schema stays the matrix-verified
  a18e158 schema — no separate matrix run applies) — ALL THREE batches
  CI-green, wave 4 CLOSED** — every batch pushed only after its local
  gate greened, per the client's batch-completion push rule.

## Session 22 (2026-12-24, financial P0 remediation wave — F-01..F-05)

- **The five P0 batches, one push each after local-gate green (per the
  client's rule): 671e457 (F-01), 561b1d4+1488891 (F-02 — the CI-only
  reserved-word fix rode F-03's push), 1488891 (F-03), b81f519 (F-04),
  4d15864 (F-05).** The two honest intermediate failing CI runs
  (51421896851: 'to' reserved word in the ExpiryConcurrency history
  queries; 51424158515: CI4 where() given a LIKE operator; 51426270169:
  staging payment_transactions.updated_at which the insert-only table
  does not carry) are all mysql-concurrency-lane authoring bugs, NOT
  product-code failures — each fixed in the next batch's commit. LESSON:
  write MySQL-only lane queries with the sibling suite's exact column
  vocabulary; SQLite tolerates reserved words and extra columns that
  MySQL rejects — the local lane can never prove the CI-only lane.
- **F-01's shape decision: NO new payment-attempt state.** The two-phase
  initiation reuses 'initiated' with NULL provider_reference as the
  durable intent shape — the state machine, TransitionGuard, and
  persistence mappings stay untouched; the conditional recordSession
  write (UPDATE ... WHERE provider_reference IS NULL, affected-rows)
  makes the reference recording idempotent under any number of
  retries/recoveries, and the winner alone appends the outbox event.
- **F-02's lock-order discipline: the expiry sweep takes its TWO locks
  in SEPARATE transactions** (markExpired's own boundary, then
  ExpireAttempts' own single-row boundary) — settlement's attempt→order
  chain never faces a multi-lock cycle. The mid-race case (expiry commit
  landing between the settlement's eligibility read and markPaid) is
  covered by the catch-re-read routing, NOT by holding more locks.
- **F-03: ADR-0019 already decided the funding policy** — the wave made
  it explicit end-to-end instead of inventing a second policy: snapshot
  funding_source + promotion_expense leg + held-for-review unknowns.
  The reconciliation equation (payable - subsidy == captured) is the
  testable form of "the discount never disappears between Checkout and
  Finance". Legacy snapshots WITHOUT the field settle under the
  DOCUMENTED platform posture (logged) — 'absent' only refuses at
  CONFIRM time, where the evaluator contract guarantees the stamp.
- **F-04 surfaced a pre-existing latent bug: ProcessRefund had no
  `use Throwable;`** — its `catch (Throwable $failure)` resolved to the
  namespace-local class name and NEVER fired: the raw provider
  exception escaped instead of the documented typed
  GatewayUnavailable. Every other money command imports Throwable
  explicitly; unqualified catch type names inside a namespace do NOT
  fall back to the global scope (PHP class resolution, verified with a
  minimal repro). The F-04 transport-failure lane is what made the
  posture actually execute.
- **F-05's anchor already existed: the creator's ledger account row
  (account_key UNIQUE from ADR-0028)** — no new balance table needed;
  RequestPayout and ProcessPayout share it with the documented order
  (account row → payout request row). The processing-time overdraw
  guard (PayoutOverdrawn) keeps requests approved for ops resolution
  rather than auto-failing them — a refund that consumed payable under
  an approved payout is an operational decision, not a state machine
  event.
- **The concurrency child script now carries five modes**
  (reconcile/webhook/settle/expire/refund/payout-request) — each mode
  boots one CI4 console + one MySQL connection and drives the REAL
  command; the pattern extends cleanly per finding.

## Session 22 (cont.) — F-06: the CI-feedback close-out of the financial wave

- **The five product batches pushed on LOCAL (SQLite) gates while their
  main-CI runs went red on the MySQL-only lane (51421896851 /
  51424158515 / 51426270169 / 51428563098 — matrix runs green at every
  SHA).** Root causes found by REA of the final run's job log, ALL
  invisible to SQLite: (1) ledger_entries.direction VARCHAR(4) never
  fit 'debit'/'credit' — a LATENT PRODUCTION schema bug every settlement
  write would hit on real MySQL; SQLite ignores declared widths;
  (2) the refund lane defaulted actorId to 9 — the refunds.actor_id FK
  fails SILENTLY inside an open InnoDB transaction (CI4: transDepth>0 +
  transException off = the statement only flags transStatus, no throw)
  → TransactionFailure::silentFailure, exactly what every refund child
  reported; SQLite runs FKs OFF; (3) the lane teardown list predates
  the finance lane — no ledger chain/payout_requests, so DELETE FROM
  users died on ledger_accounts_creator_id_foreign and poisoned every
  later test's teardown.
- **The deepest catch (run 51433194636, after the first remediation
  push): InnoDB REPEATABLE READ snapshot poisoning.** A PLAIN read
  before the anchor lock (findOrCreateCreatorAccount → lockForUpdate)
  establishes the transaction's read view BEFORE the lock: the loser
  blocks on the winner's lock, the winner commits its reservation, the
  loser proceeds — but its consistent reads (the payable/reservations
  SUMs) re-read the PRE-LOCK snapshot and never see the winner's row.
  Both P1 children were accepted. THE RULE: the boundary's FIRST
  statement must be the LOCKING read itself (locking reads read the
  latest committed state and do not establish the snapshot — the
  refund/settlement lanes were immune because their closures open with
  the lock). Fixed with lockCreatorAccountForUpdate: the IDENTITY
  locking read (unique-index equality + FOR UPDATE) as the first
  statement of both payout boundaries; the ordering contract lives in
  the interface docblock.
- **LESSON (push discipline): the batch rule has TWO halves — local gate
  green AND the Actions run monitored to completion before the next
  batch. This wave held the first and skipped the second; four red runs
  landed on main before anyone looked. The F-06 close-out pushed only
  while actively watching the runs (5ce5787 → 51433194636 caught the
  snapshot bug; dcbc541 → 51435157849 + matrix 51435158136 both
  GREEN — MysqlConcurrency 13/683, wave CLOSED).**
- **F-06 also refreshed the contract regen recipe by hand** (no local
  MySQL): migration_files sorted insert + module_migration_file_count +
  migration_blob_sha1 (sha1('blob LEN\0' + contents)) + migration_source
  text; --check-only + fixtures validate the edit without any database.

## Financial P1 follow-up — Batch A (P1-RF-01) session state (2026-12-24)

- **Context: financial P0 wave CLOSED @ b1d2232 (all runs green); the owner uploaded
  FINANCIAL-P1-REFUND-FOLLOWUP.md — two P1 items executed one at a time: Batch A
  (P1-RF-01 cumulative coupon refund allocation) FIRST, Batch B (P1-RF-02 refund
  operation identity) only after A's final Actions runs are green. Then Asset–S3 audit.**
- **A's REAL defect (REA at b1d2232): per-event flooring** — per-creator floors sum to at
  most the buyer amount and `floor(R·D/T)` per event makes many small refunds converge
  BELOW one full refund's totals. Repro: G=1000 D=100 T=900 payables 333/667 R=10 →
  booked creator reversal 10 vs required 11 (subsidy 1): one minor unit unreconciled.
- **Design shipped (ADR-0032):** finance_refund_allocations anchor (UNIQUE order_id,
  snapshotted T/D for drift detection, cumulative state + version) +
  finance_refund_allocation_creators (applied per creator); lockForOrder = identity
  locking read (allocation row AND per-creator rows FOR UPDATE together — the F-06
  snapshot-poisoning discipline holds HERE too); ONE AtomicTransaction per event
  (idempotency + deltas + ledger append + state advance + audit together);
  RefundAllocationMath = cumulative target + delta booking, ascending creator_id with
  exact remainder to the final creator; fail-closed holds for fee>0/tax>0 coupon,
  non-platform funding, over-cap, drift, negative delta.
- **The implementation caught a LATENT blocker the audit's tests never hit:
  LedgerTransaction::deriveSourceKey preferred order_id over refund_ref, so the
  source_key UNIQUE physically FORBADE a second partial refund of the same order
  ('refund_adjustment:{orderId}' collision). Corrected: refund_adjustment anchors by
  refund_ref first (settlements/payouts unchanged). Any future multi-event-per-order
  ledger kind needs the same kind-first thinking.**
- **Teardown discipline AGAIN (F-06 lesson): every new table must join BOTH teardown
  lists (tests/_support/Table.php truncateMaster + MysqlConcurrencyTestCase
  cleanConcurrencyTables) — the first integration run failed on cross-test state leak
  (order ids reused + anchors surviving) before the lists learned the tables.**
- **Sandbox note: the static PHP 8.4.13 at /home/z/php/bulk/php must be the BULK build
  (with intl; the plain cli build lacks ext-intl and CI4 boots die on 'Class Locale not
  found'). Re-download bulk/php-8.4.13-cli-linux-x86_64.tar.gz from
  dl.static-php.dev/static-php-cli/bulk/ when the sandbox recycles.**
- Local gate: Tests 1477/6767 + Security 249/790 + contract fixtures + --check-only
  (36/60/574, v4, blob 4efe56d6ec23150b2bb725db7a3711fee964c2d3). MySQL lane (RA1/RA2/RA3
  + child mode finance-refund) runs in CI — watch BOTH halves of the batch rule.
- **CLOSED (Batch A / P1-RF-01) @ 8d5d375: main CI 51456904412 (Tests 1479/6774 +
  Security 249/790 + MysqlConcurrency 16/754 with RA1/RA2/RA3 green + gate chain +
  vite) + Schema Contract Matrix 51453330858 @ 1e8dce3 (the schema-affecting commit).
  FOUR CI-feedback rounds en route — every one caught by MONITORING the run to
  completion (the two-halves rule held all batch long):**
  1. migrations:gate EXPECTED_TABLES must travel with every migration that adds
     tables (wave-1/F-06 lesson class #3);
  2. FK columns must match the REFERENCED column's exact type (users.id is Shield's
     INT(11) UNSIGNED — a BIGINT creator_id fails ONLY on MySQL 8.4; SQLite is blind
     to widths — the F-06 direction-widening lesson class #2);
  3. every account lookup inside a boundary whose RR snapshot predates the anchor
     lock must be an IDENTITY LOCKING read (lockPlatformAccountForUpdate added;
     findOrCreate's consistent read re-reads the pre-lock snapshot and races the
     winner's account creation) — lesson class #4 of the F-06 snapshot-poisoning
     family;
  4. **AtomicTransaction's poison reset is DEPTH-AWARE: only a boundary that OPENS
     the physical transaction (transDepth 0 -> BEGIN) may resetTransStatus(); a
     nested no-op BEGIN resetting the flag silently COMMITS a poisoned raw outer
     transaction (SettlePaymentSucceeded's raw transBegin + markPaid's nested
     AtomicTransaction masked S3's duplicate insert failure — deterministic, not
     flaky). Regression lanes for BOTH arms live in AtomicTransactionTest.**
- **Next: Batch B (P1-RF-02 — refund operation identity + provider correlation,
  instruction §3) starts only from this closed baseline; then the Asset–S3
  Distributed Consistency audit (instruction §5).**

## Financial P1 follow-up — Batch B (P1-RF-02) session state (2026-12-24)

- **CLOSED (Batch B / P1-RF-02) @ 252ae11: main CI 51520906655 (Tests 1501/6890 +
  Security 254/819 + MysqlConcurrency 17/852 with R3′/R4′ green + migration gate
  chain + composer audit 0 + vite). One CI-feedback round en route (1b29be7 →
  run 51520126983):**
  1. **Concurrency-lane row-order assumption (lesson class: spawned children RACE
     for row-insert order). The R4′ lane asserted the sibling's movement as
     'RFK-R4-B' against rows[1] (id ASC) — but the two spawned refund children
     have NO guaranteed reservation-row insert order; the webhook's target and
     the sibling are only knowable through the CHILD OUTPUTS (each child echoes
     its own refundRef). Any future multi-child lane must derive per-child
     expectations from the children's own outputs, never from row order or spawn
     order.**
- The mock HTTP lane grew into the refund contract: the fake PayPal server derives
  movement ids from the PayPal-Request-Id operation key (same key → SAME movement
  replay, distinct keys → DISTINCT movements) and serves GET /v2/payments/refunds/{id}
  from the movement store — the REAL cURL transport now proves the P1-RF-02
  postures at the protocol level (5 lanes: contract, replay, distinct movements,
  resource identity, 404 → null). PayPalHttpTransportLaneTest = 12 tests.
- The exact-correlation posture in one line: **the webhook lane NEVER creates
  refund rows, NEVER selects by amount, and lands unknown correlation in the
  UNMATCHED arm (payment.refund_unmatched audit — visible and held).** The
  provider key derivation 'refund-' + refundRef needs NO column — a pure function
  of persisted state (ADR-0033).
- Payment unit lane is now 182 tests (177 + the mock-HTTP refund section);
  MysqlConcurrency suite is 17 tests / 852 assertions in CI.
- The static PHP 8.4.13 bulk build at /home/z/php/bulk/php remains the runtime
  (remember: the BULK build — ext-intl — see the Batch A note).
- **Next: the Asset–S3 Distributed Consistency audit (instruction §5), starting
  only from this closed baseline.**

## Session 2026-12-24 (financial P1 follow-up — retry & recovery CLOSED, batches A–E)

- **P1-RF-02 lifecycle close (ADR-0034; instruction P1-RF-02-RETRY-REFUND-RECOVERY.md,
  baseline 0868b1d):** the ambiguous-outcome gap is closed — retry the SAME
  reservation (never a new refundRef), GET-recover a known movement, and a durable
  manual case after the safe replay window expires. Batches: A 0bea2d8 (+ gate
  feedback 413f834: MIG-CLEAN-02 — the migrations:gate manifest must learn EVERY
  new table, runs 51567454104 + 51567454246 diagnosed → 51570421068 + matrix
  51570421075 GREEN); B a029098 (canonical finalizer + RetryRefundOperation,
  51570686743 GREEN); C+D 161a793 (reconcile scan + manual resolution + fake
  server status scripting + currency guards, 51572097110 GREEN); E = R5–R10
  concurrency lane + payment:retry-refund / payment:reconcile-refunds /
  payment:resolve-refund commands + ADR-0034. CI-feedback round en route
  (8d84d58 → run 51577797366): the MySQL-lane teardown must ALSO learn new
  tables (refund_recovery_cases child-first before refunds) — the R8 durable
  case is product behavior; the gate manifest (413f834), the SQLite fixture,
  and the MySQL-lane teardown are THREE manifests that all need a new table.
  FINAL CI-GREEN 07a5657 → run 51578907047: MysqlConcurrency OK 23 tests /
  1050 assertions (R5–R10 executed on mysql:8.4, not skipped).
- **The retry/recovery posture in one line: an ambiguous outcome is either
  converged (same-key replay within the SAFE window — PayPal documented 45 days
  minus a 5-day margin, measured from first_provider_request_at which is
  committed BEFORE the first outbound call and NEVER reset) or VISIBLE (a durable
  refund_recovery_cases row with safe references only) — never a blind second
  POST, never a new reservation, never "rejected on timeout".** Null policy
  (unknown provider) = replay not guaranteed = the manual path.
- **The four surfaces stay separated (ADR-0034 §1):** create (ProcessRefund) /
  retry (RetryRefundOperation) / reconcile (ReconcileRefunds --dry-run safe) /
  manual resolve (ResolveRefundManually — actor + evidence, separately
  authorized). ALL converge through FinalizeRefundOperation (one finance event
  per refundRef, F-04 anchor order, fencing: idempotence beats fencing).
- Sandbox was recycled mid-flight: the static PHP runtime had to be re-fetched
  (bulk build php-8.4.12 to /home/z/php/bulk/php — the BULK bundle, ext-intl;
  common bundle LACKS intl — lesson stays). A fresh sandbox = no PHP; dl.static-
  php.dev/static-php-cli/bulk/ is the re-bootstrap path.
- Payment unit lane is now 219 tests / 887 assertions; MysqlConcurrency suite
  is 23 tests in CI (17 + R5–R10). Full local Tests 1555/7181 (23 env-gated
  MySQL-only skips — never local evidence) + Security 255/823.
- **Next: the Asset–S3 Distributed Consistency audit (instruction §5), starting
  only from this closed financial baseline (all §9 gate checkboxes evidenced in
  ADR-0034 + PROGRESS).**

## Session 2026-12-25 (Asset–S3 Distributed Consistency audit — batches A–C CLOSED)

- **Wave closure (ADR-0037; plan
  docs/plans/2026-12-25-asset-s3-distributed-consistency-remediation.md; issues
  #5/#6/#7; baseline 831859d):** the audit stream mandated after the financial
  P2 gate. Eight audited findings (AST-DC-01..08) + one DISCOVERED
  (AST-DC-09). Batches: A e109926 (upload machine atomic + CAS-fenced
  stage pairs through new updateWhenStatus repository CAS writes — typed
  UploadTransitionConflict distinguishes "stale in-memory view" from
  "illegal edge"; CompleteUploadSession enforces the TTL window + CAS-fences
  the completion so a mid-flight purge rolls the version insert back);
  B 18c3702+e0bb47a (asset:purge-sessions hourly purge-WITH-bytes — the
  conditional per-row DELETE resolves the complete-vs-purge race in the
  WHERE, not in app code; promotion owns its orphans both directions;
  releaseLocalPath() — the adapter interprets its own path contract);
  C 0749454+9f149a1 (configured-scheme transport + ack-able plaintext
  posture violation; sizeBytes() pre-read cap guard; presigned URLs never
  at rest + the irreversible redaction migration).
- **The one-line posture: the DB and the object store now converge from
  every direction** — purge deletes rows AND bytes; promotion cleans the
  staging object on success and the fresh final key on failure; scan temp
  files are released by the adapter that materialized them; expired
  sessions refuse completion; the size guard refuses oversized objects
  before the first byte is ferried.
- **AST-DC-09 (the session's real catch): AssetServicesProvider shipped
  with a fatal PHP syntax error (dropped '.' in the message concat) since
  its introduction commit 35eb3d2 — no test had EVER loaded the provider
  chain (the delivery feature lanes built use cases directly with fakes;
  the guest lanes return before service resolution), so the AUTHENTICATED
  buyer download request/stream routes would have fataled on first real
  request.** Lesson recorded: a route is not "covered" because its guest
  path is tested — the authenticated service-resolution chain must run at
  least once (ProxiedStreamSizeGuardTest now does, and it also caught the
  malformed fixture object key on the same route).
- CI-feedback lesson (file-list discipline): a locally-applied patch that
  is not in the batch's explicit `git add` list lands in NO commit —
  batch B's test gateway fix existed on disk and still failed CI twice
  (runs 51634656515 + 51636874751) before e0bb47a. Also: the schema
  contract's migration inventory must learn EVERY new migration file —
  data-only migrations included (matrix run 51636874668 diagnosed) — and
  the fixtures runner's static expectations (36 files/71 tables/574
  columns) had drifted across the prior waves; resynced to the contract
  (38/72/596).
- Feature-test binding lesson: the framework boot re-registers module
  BINDINGS on every request (app/Config/Events.php → registerModules), so
  overriding bindings for a feature lane is futile — seed the module's
  shared INSTANCE cache instead (ReflectionProperty on
  AssetServices::$instances survives the boot; $bindings does not).
- Suite state: Tests 1667/7718 local (30 env-gated MySQL skips) + Security
  258/828; contract fixtures + --check-only PASS (38 fingerprints); final
  CI 51638148712 + matrix 51638148794 SUCCESS on 9f149a1. Live-AWS
  behavior remains owner-side (the S3 lanes stay contract-scripted).
- **Next: the remaining owner-side scope per docs/runbooks/WAV-01-HANDOFF.md
  (staging load test, quarterly backup-restore rehearsal, WAV-01 sign-off,
  posture acknowledgments, TBD ratifications) — the agent-side audit
  streams (financial P0/P1/P2 + Asset–S3) are all CLOSED.**

## Session 2026-12-25 (FIN-CP02 — credentialless financial closure audit)

- **Checkpoint executed end-to-end from the owner instruction document** (baseline `main @ 649adc5`): REA → independent oracle → failure-injection/security review → schema property audit + matrix re-run on the current lineage → scale/measurement lane → final report. Every executable gate ran on CI's MySQL 8.4 (final `51785586016` GREEN on `329dcfe`: Tests 1699/7921, Security 258/828, MysqlConcurrency 35/2250 ZERO skips, gate chain + composer + vite green; matrix `51784007481` MySQL+MariaDB+parity all SUCCESS).
- **The audit's own catch (the oracle's whole point): F14 — the ledger is a T-account design, NOT globally-balanced double-entry** (a plain 900 settlement posts credits 1800 vs debits 900; the open 900 is exactly the payable claim). FIN-INV-04's literal per-transaction Σdebit==Σcredit reading does not hold BY DESIGN; the real conservation laws (buyer-cash equation; Σcredits−ΣΣdebits == Σpayable_credits − outstanding_subsidy) are now oracle-asserted (`FinancialReconciliationInvariantTest`). POLICY_DECISION_REQUIRED for the owner: accept the documented T-model or migrate to a globally-balanced chart.
- **F01 (P1, remediation batch required): `OrderSnapshotQuery` omits `coupon_snapshot`** — the funding-source HOLD guards are UNREACHABLE over the production seam (every couponed order settles under the platform policy; harmless today only because `Coupon::snapshot()` hardcodes 'platform'). The REC-11 oracle test documents the live posture and carries the flip-to-held expectation for the remediation batch.
- Findings F01-F14 + policy decisions PD-01..04 delivered in `docs/audit/FIN-CP02/` (REA-MAP.md + FIN-CP02-REPORT.md); no source code changed by the audit (§2.2) — remediations get their own batches.
- Scale lane recorded (never guessed): `netMinorForCreator` p50 451µs@1k / 6.5ms@10k / 66ms@100k (single-account concentrated profile; S1 optimizer scan choice recorded); payout contention 5/20/50 workers — accepted == payable at every profile (never over-reserved); 20-worker webhook replay — exactly 1 processed + 19 duplicates, one set of side effects.
- Lesson (CI-feedback, same class as every prior wave): asserting an OPTIMIZER'S PLAN CHOICE as a test invariant is inventing an SLO by the back door — §6 says record, the engine decides; and column names in raw count assertions must come from the migration, not from memory (`to_status`).
- **Next: owner disposition of F01-F14/PD-01..04 + the F01 remediation batch (spec + TDD plan + review of its own); PRODUCTION_GAPS_DEFERRED stays owner-side and is never implied by the audit's greens.**

## Session 2026-12-25 (FIN-CP02 remediation — F01 batch)

- **F01 (P1) CLOSED @ a70624e: the order-snapshot seam now projects `coupon_snapshot` decoded** — the whole defect was one missing projection key (writer/repository/model were already correct); the F-03 funding guards now fire over the REAL seam (REC-11 flipped to held: handle()==0 + audited hold + zero ledger movement; the pre-fix settle==1 posture remains as CI history in run 51785586016). New `OrderSnapshotProjectionTest` (4 tests, real repositories, id + number + NULL + malformed). Zero schema paths → migrations:gate/matrix manifest unchanged (matrix 51790961180 @ a6c835f SUCCESS); PK/FK property audit N/A for the batch (standing instruction honored: column under contract since 2026-12-21-165000).
- **CI-feedback round (the honest-history pattern): run 51790961103 @ a6c835f FAILED on the webhook-replay scale profile** — it asserted the timing-dependent processed/duplicate label SPLIT (1/19) as an invariant. Diagnosis: a resumed duplicate that races the winner into the settlement protocol answers processed-with-disposition-only — ProcessWebhook's documented "effect already in place" arms, pre-existing design, and provably unrelated to F01 (that lane's staged order carries no discount and no coupon_snapshot). Fix a70624e: assert the true invariant (20/20 success-family + persisted side effects exactly 1 webhook row / 1 verified txn / 1 markPaid / order paid once) and RECORD the observed split in the `[FIN-CP02-scale]` line (the hardcoded 1/19 was itself a measurement-honesty bug). Lesson (same class as the S-profile round): timing/optimizer outcomes are measurements to record, never invariants to assert.
- **FINAL CI-GREEN: 51792180116 @ a70624e** — Tests 1703/7932 (+35 env-gated skips), Security 258/828, MysqlConcurrency 35/2249 zero skips, migrations:gate inventory/pre/post PASSED, composer audit 0, vite ok. Sandbox had no PHP runtime this session — CI is the batch's sole executor (recorded in plan §6); static review (constructors, SELECT projections, consumers grep, docblock alignment) replaced the local lane.
- **Next: the F02–F07 auto remediation run (owner's 'lanjut auto F02–F07' authorization, 2026-12-25): F02 CLOSED first batch; F04+F05, F03, F06+F07 batches follow; F14 + PD-02..04 stay owner-side.**

## Session 2026-12-25 (FIN-CP02 remediation — F02 batch)

- **F02 (P2) CLOSED @ cde4db4: finance event subscribers propagate failures to the outbox drain's bounded retry** — the two Config\Services catch-Throwable-log closures became invokable subscriber classes (Application/Events/SettlementSubscriber / RefundAdjustmentSubscriber, injected LAZY command factories; malformed payloads still drop). The ONLY production dispatch path is the post-commit OutboxProcessor drain (EventDispatcher::dispatch has exactly ONE caller — verified first-hand); its per-row catch already retries bounded (5 attempts, 2^attempts backoff, terminal 'failed' + last_error) — the swallow marked failed bookings PROCESSED and made execution at-most-once with no auto recovery (FIN-INV-10 partial).
- **PD-01 RESOLVED agent-side** (the owner's 'lanjut auto F02–F07' instruction): finance event execution auto-retries with the same machinery every other subscriber uses; the thresholds stay NotificationRules constants (owner re-tunable). Manual replay made real: `spark finance:replay-settlement <orderId>` (idempotent — RecordOrderSettlement's own replay contract).
- **CI-feedback round (honest-history pattern): run 51806657213 @ 5ac5b8a FAILED** — the refund-subscriber dataProvider datasets were bare payload arrays instead of PHPUnit argument lists (5 errors; every other new lane green). Fix cde4db4: one-element argument lists + a STATIC provider (the 5 deprecations were the non-static provider). FINAL CI-GREEN: 51807392625 @ cde4db4.
- **Next: owner-side only — F08 (docs correction), F10 (ops decision), F14 + PD-02/PD-03/PD-04, PRODUCTION_GAPS_DEFERRED. No agent-side FIN-CP02 work is pending.**

## Session 2026-12-25 (FIN-CP02 auto-remediation run — F02–F07 all CLOSED)

Owner instruction `lanjut auto F02–F07` authorized the automatic remediation of the remaining findings. Four superpowers-pipeline batches executed (spec + TDD plan + CI evidence per batch; a mid-run history mix-up was caught and split — 7353f5f force-replaced by the clean batch sequence):

- **F02 (P2) CLOSED @ cde4db4 (CI 51807392625)** — subscriber classes, no swallow; the outbox drain's bounded retry governs (PD-01 resolved agent-side); spark finance:replay-settlement added.
- **F04+F05 (P3) CLOSED @ 716e617 (CI 51808894038)** — currency whitelist re-asserted at the settlement/payout lanes (audited fail-closed holds) + the settlement audit row inside the ONE AtomicTransaction booking boundary.
- **F03 (P2) CLOSED @ fa50677 (CI 51809825827; feedback-fix 1db0048 / 51811074003)** — LedgerBatchConservation guards appendTransaction with the documented T-account law; the CI-feedback round was the guard working for real (it rejected an unbalanced fixture) plus a mathematical over-claim correction (mis-sized payable/subsidy self-balance — the oracle's job, documented boundary).
- **F06+F07 (P3) CLOSED @ 319ac33 (green carried by 51811074003)** — ENFORCED operator gate on ResolveRefundManually (ActorContextFactory::forUserId + finance.refunds.process, audited refusals) + HTTP-proven 403 denial coverage for /admin/finance.

Audit trail annotated (additive): FIN-CP02-REPORT (F02–F07 dispositions + FIN-INV-04/06/10/11 remediated verdicts + PD-01 resolution + remediation addendum) + REA-MAP (the same rows). Sandbox had no PHP runtime all session — CI is the sole executor everywhere (plans §6, honestly recorded).
- **Next: owner-side only — F08/F10 minor dispositions, F14 + PD-02..04 policy decisions, PRODUCTION_GAPS_DEFERRED. No agent-side FIN-CP02 work is pending.**


## Session 2026-12-26 (FIN-CP02 minor dispositions — F08/F10 CLOSED)

Owner instruction `lanjut disposisi F08/F10 (kecil)` authorized the two remaining minor dispositions agent-side. One superpowers-pipeline batch (FIN-CP02-F08-F10-REM, plan docs/plans/2026-12-26-fin-cp02-f08-f10-adr-wording-reconcile-exit-code-remediation.md, baseline 255e5ea):

- **F08 (P3) CLOSED @ f3b2fbe (CI 51813770857 GREEN, first pass)** — ADR-0029 Decisions 3 & 4 amended with dated correction notes (ADR-0036 D4 precedent — the decision record stays intact): the cumulative-refund bound lives in `ProcessRefund` alone (`refundedTotalMinorFor`'s sole production caller; the webhook refund lane never opens a NEW reservation — replays resolve through the composite anchor into the no-effect arm); the webhook refund lane contains no bound check at all (the finalizer's exact-identity agreement is the lane's guard). The invariant already held; the docs now match the code.
- **F10 (P3) CLOSED @ f3b2fbe (same run)** — the ops decision resolved: a manual-review backlog is operator attention, not success. `ReconcileRefundsExitCode` (Application layer, pure mapper): 0 CLEAN (clean scan + EMPTY durable worklist — the only success), 1 SCAN_FAILURE (the pre-existing exit-1 semantics, precedence over the backlog — a failed scan is the louder alert), 2 MANUAL_REVIEW_BACKLOG (the F10 correction). The command keys summary color + exit code on the durable `listOpen` worklist (across runs, not this scan's `manualReviewHeld` alone).

Zero schema paths (PK/FK audit N/A). Local PHP lane unavailable — CI is the sole executor (plan §6). No CI-feedback round needed: first-pass green (51813770857).
- **Next: owner-side only — F14 + PD-02/PD-03/PD-04 policy decisions, PRODUCTION_GAPS_DEFERRED. No agent-side FIN-CP02 work is pending.**

## Session 2026-12-26 (HARNESS audit remediation — HARN-01..06 ALL CLOSED)

Owner instruction: the uploaded 2026-12-25 harness review (FIN-CP02-Harness-Audit.md) filed verbatim at docs/audit/HARNESS/HARNESS-AUDIT.md + the standing audit/remediation discipline. One superpowers-pipeline batch (HARNESS-REM, plan docs/plans/2026-12-26-harness-harn01-06-remediation.md, baseline e53eeb8) in four sub-batches, each with its own CI run:

- **HARN-01 + HARN-02 (P2) CLOSED @ 5c5188a (CI 51819154509 GREEN first pass)** — the drill's probe key is minted `harness/<22-hex>.txt` (the server-minted shape; the hyphenated old key was refused by BOTH adapters before any I/O — the documented storage drill could never run), and cleanup is now verified on every path once put was attempted: delete + exists() + "an unverified deletion is FAIL, never a false-green PASS". Unit lanes: the key-contract regex, the REAL LocalFilesystemAdapter round-trip, and the five audit acceptance lanes.
- **HARN-03 + HARN-06 (P2/P3) CLOSED @ 84cf466 (green carried by the CI-feedback run 51820627905 @ 4a5b075)** — `Common\Harness\HarnessDrillVerdict` (pure mapper, the ReconcileRefundsExitCode convention): `postureGate` fail-fasts `spark harness:drill minio` unless s3+clamd+SMTP (NOT_CONFIGURED exit 1, the drill factory never invoked — asserted via an invocation counter); `resolve` reports PARTIAL, never PASSED, when anything SKIPped. The command returns the mapper's exit code (F10 int-return precedent) through a public `drillFactory` seam; the command-level suite + 11 mapper lanes are green. **The CI-feedback round was an env-hygiene lesson recorded in the test itself:** the re-forcing lane overwrote the original env snapshot, tearDown "restored" local/noop into `$_ENV` for the rest of the process, and `AdapterSelection::raw`'s `$_ENV`-first precedence re-bound ProductionPostureGuardTest's adapters (run 51819938270 diagnosed); forcePosture now snapshots the ORIGINAL once (array_key_exists guard).
- **HARN-04 (P1, the audit's security remediation) CLOSED @ 2c95ef2 (CI 51821467391 GREEN first pass)** — `ClamdAssetScanner::streamFile` discriminates `fread` false (READ ERROR → `ScannerUnavailable` BEFORE the zero-length terminator: never a clean verdict on partial bytes) from '' EOF; `writeEntireFrame` sends every frame completely (short writes retried, dead writes fail closed). The red proof is deterministic by construction: a `failread://` stream wrapper (php-src path `userspace.c IS_FALSE → -1 → read_to_str → NULL → RETURN_FALSE` verified against the PHP-8.3/8.4 sources — the repo runs `php ^8.4`) drove the OLD code into returning PASSED for a partial stream; the fixed code throws, and the fake clamd's `.received` payload proves exactly the first chunk was sent and the terminator never fired.
- **HARN-05 (P3) CLOSED @ 677c99b (CI 51822283702 GREEN first pass)** — every compose image pinned to a tag verified live (GitHub/Docker Hub APIs + vendor Dockerfiles): `quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z` (the FINAL community release — MinIO community archived Feb-2026 and its Docker Hub images were removed; quay.io is the official remaining registry), `quay.io/minio/mc:RELEASE.2025-08-13T08-35-41Z`, `clamav/clamav:1.5.5-debian13-slim`, `axllent/mailpit:v1.35.1`; all three long-running services carry EXPLICIT image-native healthchecks (`mc ready local` / `clamdcheck.sh` with 6m start_period / `/mailpit readyz`); the runbook's three-healthy evidence is now achievable. YAML structurally validated (Python) — the actual compose-up/drill execution stays owner-side.

Zero schema paths (PK/FK audit N/A). Local PHP lane unavailable all session — CI is the sole executor (plan §6; red states argued, never executed locally). WebFetch/WebSearch WERE used (live tag verification; php-src fread-false proof; MinIO EOL corroboration) — frontend-design/VLM/reference-image N/A (backend/CLI/compose, per the audit itself); scale/measurement N/A (no perf-path change).
- **Next: owner-side only — the harness execution evidence pack (compose-up + `spark harness:drill minio` + the §5 attachments), the quay.io pull verification, real-provider verification (EXTERNAL-INTEGRATION-PLAN), the MinIO stand-in migration decision, and FIN-CP02's remaining owner items (F14 + PD-02/PD-03/PD-04 + PRODUCTION_GAPS_DEFERRED). No agent-side HARNESS work is pending.**


## Session 2026-12-26 (HARNESS re-audit — HARN-07 CLOSED)

The 2026-12-26 re-audit ([FIN-CP02-HARNESS-REAUDIT-2026-12-26.md](audit/HARNESS/FIN-CP02-HARNESS-REAUDIT-2026-12-26.md), filed verbatim at docs/audit/HARNESS/) verified HARN-01..06 agent-side closure at `c88d53a` (CI 51823116769) and filed the new P1: `harness:drill minio` validated posture LABELS (s3/clamd/SMTP non-empty) but never TARGET identity — `asset.s3.endpoint` optional (empty = the AWS `s3.<region>.amazonaws.com` default), SMTP "non-empty = configured", so the drill could PUT/GET/DELETE a real AWS bucket and relay mail to a production relay while reporting a MinIO run. One superpowers-pipeline batch (plan docs/plans/2026-12-26-harn-07-local-target-isolation-gate.md; commits 6c0ef51 docs + 416dfdb fix):

- **HARN-07 (P1) CLOSED @ cd42fa1 (CI 51831115427 GREEN; the implementation push 416dfdb / run 51830635708 FAILED on a PHP regex detail — see the lesson below)** — new pure `Common\Harness\HarnessTargetIsolation::gate(profile, HarnessTargetSnapshot)` + `HarnessTargetSnapshot::fromEnvironment()` (raw reads once, the Boot/AdapterSelection precedence; booleans mirror `S3SigV4Adapter::boolish`) run in `HarnessDrillCommand` AFTER postureGate and BEFORE any drill factory, for BOTH invocations. The gate requires the documented local targets ONLY: S3 endpoint loopback:9100 + `pathStyle=true` + `useHttp=true` + bucket exactly `fontmarket-harness` (empty endpoint = AWS default = denied); clamd loopback:3310 TCP (empty port resolves to the scanner's own 3310 default; empty host = unix-socket mode = denied); SMTP loopback:1025 (unset port resolves to Config\Email's 587 = production relay posture = denied; empty host stays a SKIP); `CI_ENVIRONMENT=production` rejected — and UNSET rejected too (the spark entry boots production by default; the ProductionPostureGuard precedent). Denial = `TARGET_NOT_ISOLATED` exit 1 (a new `HarnessDrillVerdict::denial()` named constructor — the VO's constructor stays private), every violation named at once, "No drill was executed … (fail-closed)". No acknowledgment bypass: real-provider smoke testing stays a separate, explicitly authorized surface, never this command. Coverage: HarnessTargetIsolationTest (30 pure lanes — all six re-audit prohibited-target lanes + ports/scheme/style/bucket/env dimensions + the uniform default-profile lanes) + 5 command-level denial lanes asserting the injected factory is NEVER invoked; the command test's setUp now forces ALL target keys (deterministic lanes; the 4a5b075 snapshot discipline). The usage docblock's `http://`-prefixed endpoint example was corrected to the runbook's host:port contract.

- **CI-feedback lesson (run 51830635708, 5 ErrorException lanes): an unmatched OPTIONAL named group in `preg_match` is simply ABSENT from `$matches` (not `''`) unless `PREG_UNMATCHED_AS_NULL` is passed — then it is NULL.** Accessing `$matches['port']` for a portless endpoint (`s3.eu-west-1.amazonaws.com`) was an "Undefined array key" warning the test runner escalates to ErrorException. The fix passes `PREG_UNMATCHED_AS_NULL` and discriminates on `=== null` (cd42fa1). Local PHP is unavailable in this sandbox — CI is the sole executor (plan §6), and the first red state was a real production-code bug, not a test artifact: exactly what the CI-feedback loop is for.

- **Design lesson: selection labels are not target identity.** HARN-03's posture gate answered "is the s3 ADAPTER selected"; HARN-07's gate answers "would the adapter talk to the DOCUMENTED LOCAL SERVICE". Two different invariants, two different gates, sequenced label-first/target-second at the same seam (before the factory). The gate is uniform across profiles because a default-profile smoke run performs the same real PUT/GET/DELETE/INSTREAM/SMTP send — a `minio`-only control would have left the identical hazard on the default invocation.

Zero schema paths (PK/FK audit N/A; migrations:gate manifest + Schema Contract Matrix unchanged). Local PHP lane unavailable all session — CI is the sole executor (plan §6). WebFetch/WebSearch not needed (all targets from the re-audit + runbook + compose, verified in-source). frontend-design/VLM/reference-image N/A (backend/CLI); scale/measurement N/A (no perf-path change).
- **Next: owner-side only — unchanged from the re-audit's gate: the harness execution evidence pack (compose-up + all-healthy `docker compose ps` + `spark harness:drill minio` output + §5 attachments to CHECKPOINTS.md), the quay.io pull verification, real-provider verification (EXTERNAL-INTEGRATION-PLAN), the MinIO stand-in migration decision, and FIN-CP02's remaining owner items (F14 + PD-02/PD-03/PD-04 + PRODUCTION_GAPS_DEFERRED). The next production-readiness checkpoint stays HOLD until that pack lands. No agent-side HARNESS work is pending.**

## Session 2026-12-26 (HARNESS re-audit v2 — HARN-08 CLOSED)

The 2026-12-26 re-audit v2 ([FIN-CP02-HARNESS-REAUDIT-2026-12-26-v2.md](audit/HARNESS/FIN-CP02-HARNESS-REAUDIT-2026-12-26-v2.md), filed verbatim at `932ba8c`) verified the HARN-07 implementation @ `cd42fa1` and CHALLENGED its closure with the new P1: the gate's `parseHostPort()` stripped a `scheme://` prefix before judging host/port while `S3SigV4Adapter` consumes the endpoint as a RAW host string and prefixes its own scheme — the accepted `http://127.0.0.1:9100` made the effective transport URL `http://http://127.0.0.1:9100/...`, whose URL-parsed host is the SCHEME TOKEN `http`, never the loopback. All five re-audit source claims were re-verified first-hand at baseline `5df0b05` before any edit. One superpowers-pipeline batch (plan docs/plans/2026-12-26-harness-harn08-endpoint-canonical-contract.md):

- **HARN-08 (P1) CLOSED @ c75706e (CI 51836378349 GREEN, first pass — no CI-feedback round)** — ONE shared canonical contract: the new pure `Modules\Asset\Infrastructure\Adapters\Storage\S3Endpoint::parse()` (in the ADAPTER'S namespace on purpose — the gate imports the TRANSPORT's contract, never the reverse) accepts ONLY canonical bare `host` / `host:port` / `[ipv6]` / `[ipv6]:port` (host charset `[A-Za-z0-9._-]`, port digits 1–65535; null for scheme/path/query/fragment/userinfo/ANY-whitespace/empty-host/empty-or-bad-port/unbracketed-IPv6). The gate's tolerant `parseHostPort()` is DELETED — `HarnessTargetIsolation` judges through `S3Endpoint::parse` (gate and transport can never parse differently again); a non-canonical endpoint is `TARGET_NOT_ISOLATED` exit 1, factory never invoked, both invocations. Defense in depth: `S3SigV4Adapter::__construct()` fails closed with the new `StorageAdapterException::endpointNotCanonical()` before any request can be sent — the adapter can never build a scheme-token URL in ANY context, harness or production. The HARN-07 positive scheme-prefixed test lane is REVERSED into the HARN-08 denial lane. The acceptance lane proves the exact effective transport URL `http://127.0.0.1:9100/fontmarket-harness/assets/...` raw + `parse_url`-decomposed (host 127.0.0.1, port 9100); the construction-fail lanes prove ZERO transport requests; 39 `S3EndpointTest` matrix lanes; the command lane denies the scheme-prefixed endpoint for BOTH invocations with the factory NEVER invoked. Runbook §2 documents the canonical form on the endpoint line.

- **Design lesson (the HARN-08 root cause): security validation must validate the EXACT value the transport consumes.** A gate that parses/normalizes differently from the consumer does not add safety — it manufactures a false green: the two readings of "endpoint" diverge precisely on the inputs that matter. Fix direction: the validating layer imports the CONSUMER's parser (gate → `S3Endpoint`), one grammar, two enforcement points (command-level exit + adapter-constructor throw). Same family as the HARN-03→07 lesson (selection labels are not target identity): every new gate must name WHICH interpretation it enforces — and that interpretation must belong to the layer that actually talks.

- **Observation (recorded, not a finding): the MysqlConcurrency suite's assertion count is run-dependent on identical code** — 2,262 @ `cd42fa1`'s run, 2,276 @ `5df0b05`'s docs-only run (identical code), 2,250 @ `c75706e`: outcome-dependent contention assertions, all passing, zero skips every run. Cross-run assertion-count deltas must not be read as regressions for that suite; a hardening batch could normalize if deterministic audit counts are wanted.

Zero schema paths (PK/FK audit N/A; `migrations:gate` inventory/pre/post PASSED, `migrate:status` clean). Local PHP lane unavailable all session — CI is the sole executor (plan §6; the first-pass green is the red/green evidence). WebFetch/WebSearch not needed (all five re-audit claims verified in-source). frontend-design/VLM/reference-image N/A (backend/CLI/adapter batch); scale/measurement N/A (no perf-path change).
- **Next: owner-side only — unchanged from the re-audit v2 decision (HOLD): the local harness evidence pack (compose-up + all-healthy `docker compose ps` + `spark harness:drill minio` output + §5 attachments to CHECKPOINTS.md), the quay.io pull verification, real-provider verification (EXTERNAL-INTEGRATION-PLAN), the MinIO stand-in migration decision, and FIN-CP02's remaining owner items (F14 + PD-02/PD-03/PD-04 + PRODUCTION_GAPS_DEFERRED). No agent-side HARNESS work is pending.**

## Session 2026-12-26 (HARNESS deep-audit — HARN-09 OPEN owner-side + HARN-10 DOCUMENTED+GUARDED)

The 2026-12-26 deep audit ([HARN-09-DEEP-AUDIT-TEST-FIRST-REMEDIATION.md](audit/HARNESS/HARN-09-DEEP-AUDIT-TEST-FIRST-REMEDIATION.md), filed verbatim at `90a66b1`) mandated an exact-pinned-image runtime proof of the MinIO healthcheck `["CMD","mc","ready","local"]` before ANY Compose change (HARN-01..08 frozen; test-first; no closure on static evidence or the upstream example). Baseline re-verified first-hand: HEAD `39577c5` / CI 51837388804; the Compose file and runbook match the audited version exactly. One superpowers-pipeline batch (plan [docs/plans/2026-12-26-harness-harn09-minio-healthcheck-proof.md](../plans/2026-12-26-harness-harn09-minio-healthcheck-proof.md)):

- **The mandated runtime proof was BLOCKED at image acquisition — and the blocker is a NEW P1 finding (HARN-10).** The acquisition path was probed exactly as a Docker client would (anonymous pull token → manifest): quay.io grants `minio/minio` and `minio/mc` EMPTY action sets while control repos (`minio/operator`, `prometheus/prometheus`) still grant anonymous `pull` — the denial is repo-specific, not a client artifact; Docker Hub's `minio/*` repositories are 404; `dl.min.io` returns 410. The GitHub-hosted runner independently reproduced the empty grants (the new lane's first green run). Externally corroborated: milvus issue #53430 + the madewithlove Feb-2026 archival account. Consequence: `docker compose up` fails at pull for every anonymous actor (including CI runners) — the owner-side evidence pack now REQUIRES `docker login quay.io` (a free Red Hat account) or the stand-in migration decision. The image pin stays frozen (the plan's forbidden list bars changing the tag as a shortcut); credentials never enter source control (PRD §13.1).

- **HARN-09 disposition: OPEN / UNCONFIRMED (owner-blocked).** The static provenance chain at the EXACT pinned tags uniformly supports Case C (NOT A DEFECT): `Dockerfile.release@RELEASE.2025-10-15T17-29-55Z` copies `mc*` (and `curl*`) into `/usr/bin` of the ubi9-micro runtime (the server image SHIPS mc); `mc@RELEASE.2025-08-13T08-35-41Z` `config-v10.loadDefaults()` auto-registers the built-in alias `local` → `http://localhost:9000` on every fresh config (`MC_CONFIG_DIR=/tmp/.mc`); `cmd/ready-main.go` builds an ANONYMOUS cluster-health client — healthy → exit 0, otherwise a 5s loop bounded fail-closed by the Compose healthcheck timeout/retries; the upstream Compose at the pinned server tag uses the identical healthcheck. Per the plan's own honesty rule this does NOT close HARN-09 — the runtime proof stays owner-side, now with the quay-login prerequisite. NO Compose change was made.

- **The self-healing proof infrastructure landed (test-first, per the plan §4):** `.github/workflows/harness-harn09.yml` + `scripts/harness/harn09-compose-proof.sh`. Always-on compose-contract assertions over the RENDERED contract (the exact healthcheck array, `service_healthy` gating, pinned images, frozen ClamAV/Mailpit surfaces, loopback-only bindings, zero weakened-gate patterns); the HARN-10 registry probe recorded EVERY run; the FULL live matrix (H09-T01..T08 + T10 negative control — digests, in-image mc + built-in alias, healthy transition, healthcheck exit codes, initializer completion, bucket + anonymous policy, restart persistence, negative control) that executes the moment pull access exists (anonymous re-opening OR `QUAY_USERNAME`/`QUAY_TOKEN` repository secrets). While denied, the matrix records a notice and is skipped — the composer-audit RECORD-ONLY precedent applied to an external registry condition, explicitly NOT a healthcheck proof. The runbook §1 documents the verified acquisition state + the login prerequisite.

- **CI-feedback round (the depends_on renderer lesson):** run 51898255672 FAILED — the strict whole-map equality `cb['depends_on'] == {'minio': {'condition': 'service_healthy'}}` missed the Compose renderer's `{'condition': 'service_healthy', 'required': true}` normalization. Fix @ `f3ce8d6`: pin the `condition` key exactly (semantics unchanged, hard-fail intact); the ports assertion accepts both renderings (compact string or normalized object). Lesson recorded: assert the CONTRACT SEMANTICS of a rendered document, never its whole-map shape — renderers normalize.

- **Verification instrument note for future sessions:** the sandbox has no Docker/PHP lanes — the quay.io registry API (anonymous token → JWT decode → action grant) is a first-class REA instrument and cross-checks exactly what a `docker pull` would experience; GitHub Actions runners double as an independent network vantage point.

Zero schema paths (PK/FK audit N/A; `migrations:gate` manifest + Schema Contract Matrix unchanged). Local PHP lane unavailable all session — CI is the sole executor (plan §6). WebFetch/WebSearch used for the external corroboration only (all registry probes first-hand). frontend-design/VLM/reference-image N/A (backend/CI batch); scale/measurement N/A (no perf-path change).
- **Next: owner-side only — the HARN-09 runtime evidence pack now REQUIRES `docker login quay.io` first (a free Red Hat account) or the stand-in migration decision: compose pull/up, all-healthy `docker compose ps`, `php spark harness:drill minio`, attached to CHECKPOINTS.md; optionally define QUAY_USERNAME/QUAY_TOKEN repository secrets to let the HARN-09 CI lane record the live-matrix evidence automatically. Then real-provider verification (EXTERNAL-INTEGRATION-PLAN), the MinIO stand-in migration decision, and FIN-CP02's remaining owner items (F14 + PD-02/PD-03/PD-04 + PRODUCTION_GAPS_DEFERRED). The next production-readiness checkpoint stays HOLD until that pack lands. No agent-side HARNESS work is pending.**

## Session 2026-12-26 (STOREFRONT re-audit — Batch A CLOSED: FM-ST-03 + FM-ST-04 + FM-ST-10 + FM-ST-11)

The 2026-12-26 storefront re-audit ([FONTMARKET-STOREFRONT-REAUDIT-2026-12-26-v1.md](audit/STOREFRONT/FONTMARKET-STOREFRONT-REAUDIT-2026-12-26-v1.md), filed verbatim at docs/audit/STOREFRONT/ @ `fa37a3b`) audited HEAD `39577c5` and HELD the storefront workflow checkpoint on 14 findings (FM-ST-01..14). All four Batch A claims were re-verified first-hand at the working HEAD `b568673` (git diff over the identity/email surfaces between the two baselines is EMPTY). One superpowers-pipeline batch (plan [docs/plans/2026-12-26-storefront-fm-st-batch-a-identity-correctness.md](../plans/2026-12-26-storefront-fm-st-batch-a-identity-correctness.md)) executed the re-audit's recommended next batch (§8 Batch A — identity correctness, test-first):

- **FM-ST-03 (P1) CLOSED @ `3108961` (green [51937199534](https://github.com/aqrorder-spec/fontmarket/actions/runs/51937199534) @ `32bf582`, after two CI-feedback rounds below)** — `ResetPassword::handle()` now runs claim-first inside ONE `DatabaseProvider::transact()`: the ATOMIC conditional consumption (`WHERE consumed_at IS NULL`) is the FIRST write — the row-lock claim. A parallel request with the same token blocks on the row, then reads `consumed_at NOT NULL` (0 affected rows → false) BEFORE any password write of its own — exactly ONE winner, the FINAL password is the winner's, one consumption, one completed audit row; a password-persistence failure throws → full rollback → the same link stays retryable; the completed audit lands after commit (the RegisterUser precedent). Real concurrency evidence: the new `reset` child mode in `tests/mysql-concurrency/support/settle_child.php` + `ResetPasswordConcurrencyTest` — two independent CI4-booted child processes over the migrated MySQL 8.4 schema driving the REAL command; `password_verify` against the persisted `auth_identities.secret2` (type `email_password`) proves the winner-only invariant. The lane's teardown list gained `identity_tokens` + `auth_identities` (child-first before `users` — the F-06 lesson).

- **FM-ST-04 (P1) CLOSED** — `GET /auth/verify` renders the new `app/Views/auth/verify.php` confirmation page with ZERO state change (the double-GET prefetch lane: an email gateway scanner can never burn the single-use token); only the deliberate, CSRF-protected, rate-limited (10/60s) `POST /auth/verify` consumes it; single-use/expiry/garbage/superseded + generic AUTH-001 rejection semantics unchanged; the emailed link URL is unchanged and now lands on the confirmation page.

- **FM-ST-10 (P2) CLOSED** — `RequestPasswordReset` audits `'delivered' => true/false` (the bool AND the Throwable path — the `RequestEmailVerification` convention); the client flash stays generic (a rejecting `SpyEmail` lane asserts the identical redirect + the `delivered:false` audit context).

- **FM-ST-11 (P2) CLOSED** — `CiEmailSender::send()` calls `clear(true)` on the shared CI4 email service BEFORE configuring each message; the RecordingEmail double SUBCLASSES the real framework Email class (real accumulation semantics, `send()` intercepted) and the leftover lane stages CC/BCC/reply-to/custom-header/attachment between a FAILED send and the next message — nothing crosses (auto-clear only runs on success; `setTo` replaces recipients while the other channels accumulate).

- **CI-feedback lessons (two rounds, both test-instrument fixes — zero production-code change):** (1) run 51935614265 — docblock prose containing `set*/clear*` embeds an early comment-close `*/` and parses the rest of the line as code ("unexpected identifier runs"); scan new files for `\w\*/\w` prose before pushing. (2) runs 51936007974/51936571818 — CI4's `setSubject()` writes NO `$subject` property: the raw value is stashed in `tmpArchive['subject']` while the 'Subject' HEADER is MIME Q-encoded (`=?UTF-8?Q?Subject=20one?=`); assertions on message state must read the state the transport actually consumes.

- **Design lesson:** the OLD reset ordering (persist-then-consume) was a write-then-guard race the atomic consumption could not fix alone — its atomicity protected only the token row, while the password write raced ahead of it. Serialization requires the GUARD (the claim) to be the FIRST write inside the transaction, not the last write outside it.

Zero schema paths (PK/FK audit N/A — no `*/Database/Migrations/**` touched; `migrations:gate` manifest + Schema Contract Matrix unchanged). Local PHP lane unavailable all session — CI is the sole executor (plan §6). frontend-design/VLM/reference-image N/A (no browser capture path — the re-audit's own §7 limitation stands); scale/measurement N/A (no perf-path change).
- **Next: agent-side Batch B per the re-audit §8 order (FM-ST-01 root storefront landing + FM-ST-02 product-detail purchase CTA), then Batch C (FM-ST-07 wishlist UX + FM-ST-09 specimen attribute); Batch D remainder (FM-ST-12 boot guard) and Batch E (FM-ST-13 matrix reconciliation) after that. Owner-side unchanged: the MFA decision (FM-ST-05), post-reset session revocation (FM-ST-06), newsletter/subscribe scope (FM-ST-08), production sender/SMTP + DNS/bounce evidence (FM-ST-12), the k6 staging run (FM-ST-14), the browser/VLM pass, plus the standing HARNESS owner gates (quay login / stand-in decision) and FIN-CP02 owner items. The storefront checkpoint REMAINS HOLD.**

## 2026-12-26 — STOREFRONT Batch B (conversion surface) closure memory

- **FM-ST-01 (P1) CLOSED** — the Catalog module's own route file registers the root `/` with the route-level `'namespace'` option (`['as' => 'storefront-home', 'namespace' => 'Modules\Catalog\Presentation']`); verified against CI 4.7.7 `RouteCollection::create()` BEFORE use (options['namespace'] is prepended when the handler string carries no namespace; a leading backslash also suppresses the prepend). The published-products listing `PublicCatalogController::index` is the marketplace landing — the SAME surface as `/catalog/products` (the view's filter/pagination links are hardcoded to the canonical route, so rendering at `/` never forks the targets). The Home controller + welcome view are deleted; the maintenance `''` URI pattern keeps the root gated. The two pre-existing feature lanes that `get('/')` (SecureHeadersTest, ActorContextSingleBuildTest) keep passing because the catalog listing answers 200 under the shared test schema.

- **FM-ST-02 (P1) CLOSED** — the add-to-cart form submits identifiers + quantity ONLY (hidden product_slug, radio license_option_id, number quantity bounded by the CartRules constants rendered inline); the price column is display-only text and a regex lane asserts no `<input name="price*"` exists. The unpriced rule mirrors the server exactly: an option is submittable iff `price_override` OR the product `price_amount_minor` resolves — otherwise the radio renders `disabled` (constraint validation skips disabled inputs, and a missing option id is refused server-side anyway — belt and braces). The server-side chain was ALREADY complete (AddItemToCart scopes the option to the product); only the view lacked the buyer action.

- **CI-feedback lesson (round 129a812, run 51942314674):** CI4's BaseBuilder refuses a `delete()` without a WHERE/LIKE clause — test tearDown cleanup must use the established `Tests\Support\Table::clear()` helper (raw DELETE + sqlite_sequence reset) instead of a bare builder delete; all 7 errors were the new lane's tearDown while every lane body itself had passed (the diagnosis order matters: read the error list first, then decide production vs instrument).

- **Test-instrument lessons:** (1) `assertSeeElement` attribute selectors take the BARE form `input[name=product_slug]` — the DOMParser's parseSelector splits on `=` and would double-quote a quoted value into the XPath; (2) DOM-based `assertSee` text matching may re-serialize entities — for markup-shape assertions use the raw-body convention `(string) $result->response()->getBody()` + `assertStringContainsString` (SiteNameRenderingTest/MaintenanceModeFilterTest precedent); (3) the journey lane's cross-module read (checkout landing shows `product_display_name` from the cart snapshot) was verified against `CartItemView::toArray()` BEFORE writing the assertion.

- **Ordering detail that bit once:** attribute-order-sensitive regexes over rendered markup (`name=... value=... checked/disabled`) require the view's attribute order to match the regex — keep the radio's `value` before `checked`/`disabled` in both branches, or assert order-agnostically.

- **Journey scope:** the re-audit's "form → cart row → checkout initiation" is provable HTTP-level in the SQLite feature lane because `InitiateCheckout` writes only `checkout_sessions` (+ the outbox row) — no order exists until confirm; the landing page for an orderless session renders without any payment seam call.

Zero schema paths (PK/FK audit N/A; migrations:gate manifest + Schema Contract Matrix unchanged). Local PHP lane unavailable all session — CI is the sole executor. frontend-design/VLM/reference-image N/A (no browser capture path — the re-audit §7 limitation stands); scale/measurement N/A (the root reuses the catalog listing's existing query budget).
- **Next: agent-side Batch C per the re-audit §8 order (FM-ST-07 wishlist UX + FM-ST-09 specimen attribute one-character fix + rendered-markup regression), then Batch D remainder (FM-ST-12 boot/configuration guard), then Batch E (FM-ST-13 ledger/matrix reconciliation). Owner-side unchanged: MFA (FM-ST-05), session revocation (FM-ST-06), newsletter scope (FM-ST-08), production sender/SMTP evidence (FM-ST-12), k6 staging (FM-ST-14), the browser/VLM pass, plus the standing HARNESS owner gates (quay login / stand-in decision) and FIN-CP02 owner items. The storefront checkpoint REMAINS HOLD — §9 minimum blockers left: FM-ST-09 + FM-ST-12.**

## 2026-12-26 — STOREFRONT Batch C (engagement UX) closure memory

**FM-ST-09 (the one-character class of bug):** a single stray `"` inside an HTML attribute NAME (line 114 of the detail template) silently killed the ENTIRE specimen interaction — the HTML tokenizer absorbs the quote INTO the attribute name, so the emitted attribute is literally `data-fm-specimen-preview"` and `querySelector('[data-fm-specimen-preview]')` never matches (the JS exits at its `!preview` guard). The regression lane now pins the raw body: the attribute name must be followed by whitespace (never by a quote) — the malformed form is assert-never-returns. Lesson: for any data-* JS-binding hook, lock the RENDERED markup (raw-body regex on the exact name + delimiter), not just the template's presence — the browser is the only executor that can observe the tokenizer's absorption, and it is owner-side.

**FM-ST-07 (module-direction resolution):** Engagement already depends on Catalog (WishlistQuery composes published cards through `publicCatalogQuery`), so a wishlist-list read inside the Catalog detail controller would invert to Catalog→Engagement. The resolution: Presentation-layer cross-module QUERY seams are already sanctioned by precedent (`PublicCatalogController`→`AnalyticsServices`; `CreatorProductPricingController`→`LicenseOptionQueryInterface`) — the detail controller reads the viewer's owned lists through `EngagementServices::wishlistQuery()` (owner-scoped, first page only, graceful degradation to the manager link on ANY failure), while the form's POST target is a NEW Engagement route so the command chain stays inside the Engagement module (pure URL-level seam like the cart form). The account view's stale doc-block claim ("add-by-product form — the storefront product page links into it") was the design's paper trail: the intent existed, the wiring never did.

**CI-feedback lesson (round b018205, run 51945703495):** CI4's `DOMParser::parseSelector` selector grammar is `attr=value` ONLY — the `[$name, $value] = explode('=', $text)` split fatals with "Undefined array key 1" when the selector carries a BARE attribute with no value (`input[data-fm-specimen-text]`). For bare-attribute presence assertions use the raw-body markup convention: `assertMatchesRegularExpression('/<input[^>]*\sATTR[\s>]/', $body)` — the `[tag + attr + delimiter]` regex pins the hook exactly (the `<input` anchor keeps `-size` distinct from the `-size-value` span). The 8 wishlist lanes (all attr=value selectors) had passed on the FIRST pass — the failure was instrument-only, zero production-code change.

**Route-literal subtlety:** adding `POST wishlists/items` (2-segment literal) inside a group whose existing patterns are 3-segment `(:num)/items`-style is collision-free BY CONSTRUCTION (CI4's `(:num)` compiles to `(\d+)`; `items` is non-numeric and the segment counts differ) — but verify the disjointness claim against the compiled regexes, not by testing order, when adding any literal next to parameterized siblings.

Zero schema paths (PK/FK audit N/A; migrations:gate manifest + Schema Contract Matrix unchanged). Local PHP lane unavailable all session — CI is the sole executor. frontend-design/VLM/reference-image N/A (no browser capture path — the re-audit §7 limitation stands); scale/measurement N/A (the wishlist read is one owner-scoped page query, page-size-bounded).
**Next: agent-side Batch D remainder per the re-audit §8 order (the FM-ST-12 production sender boot/configuration guard), then Batch E (FM-ST-13 ledger/matrix reconciliation). Owner-side unchanged: MFA (FM-ST-05), session revocation (FM-ST-06), newsletter scope (FM-ST-08), production sender/SMTP evidence (FM-ST-12), k6 staging (FM-ST-14), the browser/VLM pass, plus the standing HARNESS owner gates (quay login / stand-in decision) and FIN-CP02 owner items. The storefront checkpoint REMAINS HOLD — the §9 minimum blocker set is now only FM-ST-12.**

## 2026-12-26 — STOREFRONT Batch D remainder (production email gate) closure memory

**The dual-entry boot-gate discipline, reapplied:** CI 4.7's `pre_system` event fires ONLY on the web path — `Boot::bootSpark()` never calls `CodeIgniter::run` — so ANY boot-time guard must be wired at BOTH the web `pre_system` listener AND the repo `spark` entry (the ERN-6 precedent). The spark entry runs guards AFTER the composer autoloader + DotEnv load but BEFORE `Boot::bootSpark` — meaning: (a) PSR-4 classes resolve, (b) raw `$_ENV/$_SERVER/getenv` values are DotEnv-filled, but (c) the CI4 `env()` helper and `service()`/`config()` factories DO NOT exist yet. A boot guard must therefore use ONLY raw superglobal resolution — and must NEVER instantiate a `BaseConfig` subclass there: `registerProperties()` needs `service('locator')` (registrar discovery is enabled in this app), which is fatal pre-boot.

**The mirror-and-drift-lock pattern for config defaults:** when a guard needs the shipped file defaults of a config class it cannot instantiate pre-boot, carry them as constants and REGRESSION-LOCK them against the live class (a test instantiates the REAL config inside the booted test framework and asserts every mirror equals the live default). Drift between the guard's mirrors and the config file then becomes a red test, not a silent behavioral divergence. Absent-vs-blank env semantics matter too: CI4's `.env` line `email.SMTPHost =` sets a PRESENT-BUT-BLANK value (an explicit empty override), which must stay blank — only an ABSENT key falls back to the shipped default.

**CI-feedback lesson (round 0bef751, run 51950846698):** a lane asserting `assertStringNotContainsString('<field-name>')` over a refusal message whose violation remediation tail NAMES ALL the field keys as configuration documentation will false-fail — assert the precise `'<field> is blank'` forms instead. Broad substring assertions must target the INVARIANT (the blank-field claim), never a token that legitimately appears in the message's remediation documentation.

**Independent ACK envs per deferral concern:** the FM-ST-12 gate uses `FONTMARKET_ACK_EMAIL_POSTURE`, deliberately separate from the ERN-6 `FONTMARKET_ACK_UNSAFE_POSTURE`: an owner who acknowledged the S3/AV storage deferral has NOT thereby accepted a broken email posture. Coupling unrelated deferrals through one ACK env creates silent bypasses — one env per independent owner decision, each logged loudly on every acknowledged boot.

Zero schema paths (PK/FK audit N/A; migrations:gate manifest + Schema Contract Matrix unchanged). Local PHP lane unavailable all session — CI is the sole executor (the standing constraint). **Next: agent-side Batch E per the re-audit §8 order (FM-ST-13 engagement-status ledger/matrix reconciliation vs ADR-0026). Owner-side unchanged: MFA (FM-ST-05), session revocation (FM-ST-06), newsletter scope (FM-ST-08), the FM-ST-12 deliverability evidence (real sender domain, SMTP, SPF/DKIM/DMARC, bounce/rate, real delivery for the five template families), k6 staging (FM-ST-14), the browser/VLM pass, plus the standing HARNESS owner gates (quay login / stand-in decision) and FIN-CP02 owner items. The storefront checkpoint REMAINS HOLD — the §9 minimum blocker set is fully retired AGENT-SIDE; FM-ST-12's release gate closes only on the owner-side deliverability evidence.**

## 2026-12-26 — STOREFRONT Batch E (engagement-status ledger/matrix reconciliation) closure memory

**FM-ST-13 / AUD-ST-08 CLOSED — the agent-side storefront remediation is now COMPLETE (FM-ST-01..04, 07, 09, 10, 11, 13 all closed agent-side; the rest are owner-side gates).** The reconciliation itself: seven book surfaces still recorded the Engagement module as an inert post-MVP placeholder while the code reality was ACTIVATED (ADR-0026) and CI-VERIFIED — the completion matrix even contradicted itself (summary table N/A ×6 vs its own §2.18 CI-VERIFIED). Every surface now matches the code, with history preserved via SUPERSEDED→ADR-0026 markers.

**Lessons:**

- **An activation batch MUST write its ledger rows when it lands code.** The 2026-12-22 Engagement activation (72b55cf → c6959ad, green 51122232125) wrote zero PROGRESS/MEMORY/SDD rows — every book that cited the old "inert placeholder" state (the flow CSVs, the audit README disposition, the SDD risk cell, MEMORY's lesson, the matrix summary row) silently went stale. The structural prevention is the `EngagementAuditDocsConsistencyTest` guard lane: a docs-vs-code drift of this class now fails CI instead of surfacing in a re-audit months later.
- **Lowercase-blob reuse trap (the CI-feedback round, run 51957066643):** when a lane lowercases a haystack for one vocabulary check, every LATER contains-check against that same variable must use a lowercase needle — 'ADR-0026' can never match inside a blob already passed through strtolower(). Same class as the substring-vs-invariant lesson of Batch D: normalize once, then assert in the normalized space (or keep the original-case haystack for case-sensitive tokens).
- **Supersession, never silent rewrite:** the audit README's MISSING disposition, the matrix's session-14 discrepancy notes and the MEMORY lesson all keep their original text with a SUPERSEDED marker + ADR pointer — the vocabulary discipline (N/A carries a reason; MISSING is a designed state) stays valid for FUTURE post-MVP modules; only the Engagement application was superseded.
- **Scope honesty cuts both ways:** the reconciled rows neither understate (the module is CI-VERIFIED with real lanes, not N/A) nor overstate (social follow keeps an explicit out-of-ADR-0026-scope row — never claimed, never re-flagged as a gap).
- **Zero schema paths** (PK/FK audit N/A; migrations:gate manifest + Schema Contract Matrix unchanged); the standing constraint held all session (local PHP unavailable — CI the sole executor; the red→green design of the guard lane was recorded in the plan and proven by the one-round CI-feedback loop).

## 2026-12-26 — STOREFRONT Batch F (FM-ST-15 transactional email verification) + HARN-09 Batch G closure memory

**FM-ST-15 CLOSED agent-side — the email-verification mutation sequence (claim → sweep → profile stamp → success audit) is ONE serialized transaction now; HARN-09 re-verified honestly (STATIC VERIFIED / RUNTIME BLOCKED — REGISTRY ACCESS).** Lessons:

- **The audit-boundary decision rule, applied:** the success audit goes INSIDE the transaction iff the writer shares the transactional connection — this repo's `AuditWriterInterface` is contractually "Safe to call inside an open database transaction" and `DatabaseAuditWriter` inserts via the SHARED connection that joins the caller's transaction, so a rollback takes the audit row with the state change. The RegisterUser/ResetPassword audit-AFTER-commit postures are those commands' own documented choices (their audits deliberately follow the commit), never a general constraint to copy blindly — read the writer's contract first, then place the call.
- **The phpunit-parent registrar gap (CI-feedback round 51966789497):** a `CIUnitTestCase` parent process that never runs a feature request has NOT fired the kernel's `pre_system` module registrar chain — any lane staging through a kernel-resolving service (`IdentityServices::registerUser()` → `service('outbox')`) must call `\Config\Services::registerModules()` explicitly in setUp, the IDENTICAL registrar call the standalone child scripts make at boot. The older concurrency lanes dodged this by constructing repositories directly (`new ShieldUserRepository()`), which is why the gap surfaced only now — the env-gated skip happens in parent::setUp() BEFORE the call, so skipped lanes never reach it.
- **The red-phase-via-CI pattern, proven:** author the tests-only commit against the BASELINE constructor signature so the failures are clean ASSERTION failures (not signature errors), push it, let its CI run BE the red evidence (command + exit code + the two predicted failure messages verbatim), then land the fix immediately — the no-permanently-failing-branch rule holds by construction. Predicting which lanes are guards (pass at red) vs red (fail for the expected reason) and RECORDING that prediction in the plan makes the red evidence honest, not performative.
- **Guard-lane honesty:** the concurrency lane F15-T06 was labeled a GUARD from the start (the conditional claim was already race-safe at baseline; the missing invariant was the all-or-nothing AROUND it) — it passed at the red phase, executed in the green run's MySQL step (MysqlConcurrency 37/2327 zero skips), and was never claimed as red evidence. Same discipline for T03/T04/T05.
- **HARN-09's machine-reported outcome vocabulary:** the workflow summary now writes static PASS vs runtime BLOCKED-SKIPPED vs the explicit disposition line into `GITHUB_STEP_SUMMARY` on EVERY run — a green workflow conclusion can never again imply a runtime pass while registry access is denied; the live matrix auto-executes the moment anonymous grants return or the owner wires `QUAY_USERNAME`/`QUAY_TOKEN` repository secrets. Shared-file discipline held: HARNESS-AUDIT gained only the append-only §12; the §1–§11 history is byte-identical.
- **Zero schema paths** (PK/FK audit recorded in the plan doc — `identity_tokens` UNIQUE token_hash / KEY(user_id,purpose) / FK user_id→users.id CASCADE with `consumed_at NULL` the claim column; `user_profiles` UNIQUE user_id 1:1 / FK CASCADE; a user without a profile is LEGAL DB state, which is exactly why the missing-profile seam is testable); the standing constraint held all session (local PHP unavailable — CI the sole executor; the red→green loop rode three runs 51966201565 → 51967801578 → 51969127752). **Next: owner-side gates unchanged — the storefront checkpoint REMAINS HOLD (FM-ST-12 deliverability, FM-ST-05/06/08 decisions, FM-ST-14 staging, the browser/VLM pass, the HARNESS registry/owner-evidence gates, FIN-CP02 owner items).**

## 2026-12-27 — HARNESS Batch H (HARN-09 RF-01..03 runtime-proof hardening) closure memory

- **The same-step `$GITHUB_ENV` semantics:** writing `VAR=... >> "$GITHUB_ENV"` takes effect for SUBSEQUENT steps, never the step that writes it — a same-step consumer sees the variable unset. The first green run shipped `registry: unknown` in the manifest for exactly this reason (the disposition stayed correct only via the runtime-BLOCKED branch). Lesson recorded twice over: assign the plain shell variable for same-step use, AND inspect the uploaded evidence artifact after the run — the green conclusion alone would have shipped the defect silently.
- **The shell-function-to-external-command class of bug:** `timeout 90 dcneg up ...` passes a bash FUNCTION to the external `timeout` binary, which can never invoke it (exec format failure, rc 127) — and the baseline's negative control would have MISREAD that rc as "createbuckets blocked". A lane that cannot physically execute can still read as a pass; route bounded waits through a generated exec helper (`printf %q` + `exec`), and prefer plain `docker run` + a discovered network over `compose run` when the container_name override semantics are uncertain — the override-collision ambiguity disappears entirely.
- **Red-phase locally when the surface is bash-testable:** unlike the PHPUnit lanes (local PHP unavailable — CI is the sole executor), the HARN-09 harness surface is bash+python3, so the RED evidence (66 failing lanes, exactly the intended reasons) is a first-hand sandbox run with CI only re-verifying the green. Choose the red-phase venue by toolchain availability, and always record which venue produced the evidence.
- **Container names are global; project names do not namespace them:** a dedicated `-p <project>` never isolates explicit `container_name` values — isolation requires per-run generated overrides for every service the lane starts, and grep-enforced source invariants (no `docker <verb> <fixed-name>` targets, nothing touching the developer default project) keep the class from regressing.
- **Machine-evidence vocabulary is enforced, not prose:** the manifest (BLOCKED/SKIPPED/NOT_RUN/FAIL/PASS + reasons + files-absent + checksums + separate ci_job/release_gate fields) is the single source the summary renders from — the retired "not release-blocking" wording is grep-banned across the script/module/workflow so the CI-job-vs-release-gate confusion cannot silently return.

## 2026-12-27 — ASSET-S3 direct-migration audit (Batch ASSET-S3-A) memory

- **A work order with its own audit baseline gives the strongest possible revalidation: HEAD == baseline.** When the owner pins the audited SHA in the instruction document, the "re-check current HEAD; if code changed, document the delta" clause resolves to a zero-drift proof (rev-list count 0 + ancestor check) — record it explicitly in the audit report instead of skipping the step; it converts re-verification from a risk into evidence.
- **Read the docblocks before the code:** the repository's own seams announce the gaps. `InitiateUploadSession`'s "or, later, a presigned PUT — STR-003 seam", `upload.php`'s "the direct-to-storage presigned path is the STR-003 seam, owner-deployed", and `StorageAdapterInterface::copy()`'s "SHOULD keep the content type of the source object" each independently confirmed a work-order finding (AST-S3-01 twice and AST-S3-02 respectively) before any behavioral tracing was needed.
- **A frozen contract can bake in the defect it must later shed:** the interface docblock that mandates source-MIME preservation on `copy()` is not neutral documentation — it is the AST-S3-02 root expressed as a contract. When S3-M04 extends `copy()`, the docblock line itself must be amended, or a future adapter author will re-derive the metadata-blind behavior from the "frozen" text.
- **Compounding findings compound on the wire:** AST-S3-02 (object metadata left as `application/octet-stream`) and AST-S3-08 (presigned GET without response overrides) are individually P2/P1-severity but jointly produce a buyer-facing download served with the wrong MIME and an opaque-key filename — audit findings must be evaluated for interaction, not just individually.
- **Row-first cleanup deletes the retry anchor:** `PurgeExpiredUploadSessions` conditionally deletes the DB row BEFORE deleting the staged bytes, so a failed byte delete can never be retried (the next sweep has no row to find) — a docblock claiming "the next sweep retries the bytes" is aspirational, not factual. Ordering cleanup as bytes-then-row (or recording durable retry work) is the S3-M09 lesson; audit every cleanup seam for which order the anchor disappears in.
- **Absence of a route is also a finding, and also a protection:** the `public`/`derived` visibility classes have zero serving endpoints — feature absence (AST-S3-09) that simultaneously guarantees no master exposure today. Freeze BOTH facts: when S3-M07 adds the preview route, the allowlist must be proven to deny masters, not merely to serve approved previews.
- **Owner-gap registers must be seeded at audit time, not at implementation time:** the production-only items (IAM/BPA, real-bucket drills, CDN topology, toolchain licenses) were recorded in this audit's §7 with IDs PG-S3-01..10 BEFORE any code exists, so no later checkpoint can claim them implicitly green — the S3-M10 register then only refreshes statuses.

## 2026-12-27 — ASSET-S3 S3-M01 contract freeze (Batch ASSET-S3-B) memory

- **A characterization freeze's guard lanes can fail on their OWN comparison machinery while the contract itself holds.** Both S3-M01 guard failures were self-bugs: an allowlist of repo-relative paths compared against ABSOLUTE runner pathnames (three adapter definitions flagged as violations of the very invariant they define), and a doc guard asserting the literal token `AST-S3-06` where the report documents the pair under the ONE combined heading `AST-S3-05/06`. Diagnosis rule: when a guard fails, first ask "is the guard's own reference data wrong?" before touching anything the guard observes — read the document/path the guard asserts against, in the form it is actually written.
- **The in-class `use DatabaseTestTrait;` resolves against the file's CURRENT namespace** — an un-imported framework trait is a file-load FATAL (zero lanes execute, no test output at all), not a per-lane failure. Every SQLite feature lane must import `CodeIgniter\Test\DatabaseTestTrait` explicitly; the failure mode is silent in local review because local PHP is unavailable and only CI sees the load.
- **A green-first-pass characterization run over the unchanged implementation is the strongest freeze evidence there is:** CF-01..CF-10 passed on their first executed run (run 51989301904, 1909/8808) — the plan's "any failure is either a lane bug or a genuine contract discovery (STOP)" rule never had to choose, because the failures were provably lane-side. When a freeze batch fails, classify each failure as lane-bug vs discovery BEFORE any fix; the classification is the batch's core evidence.
- **Repo-relative, forward-slash-normalized paths are the only stable comparison currency for file-scanning guards** (GUARD-A's fix): runner absolute paths, OS separators, and ROOTPATH spellings all vary — normalize at the collection boundary (`productionPhpFiles()`), never at each comparison site.
- **The freeze net pays for itself at the NEXT batch:** S3-M02 (presign wiring + sealing) now has a machine-checked definition of every behavior it must not break — including the two invariants the wiring will be most tempted to bend (the version-row facts measured server-side, and the grant-row redaction), both already locked by DB-row assertions rather than entity returns.

## 2026-12-27 — ASSET-S3 S3-M02 (direct presigned upload + sealing) memory

- **CI4's TestResponse has NO getBody() — and its __call returns NULL for unknown methods instead of erroring.** Every `$response->getBody()` in a feature lane silently decodes to '' (statuses still assert fine), which masquerades as "the controller returned an empty body" when the body was there all along. Always use `$response->response()->getBody()` (the actual Response object) — the StorefrontHomeTest precedent was right there in the repo.
- **`null ?? 'default'` cannot assert JSON null:** the coalescing operator treats an explicit null as absent — `assertNull($payload['x'] ?? 'unset')` fails on the CORRECT response. Assert `arrayHasKey` + `assertNull` separately when the contract is "the key exists and is null" (the capability fallback payload).
- **A seal copy is only needed where a mutable key is client-reachable:** the first implementation sealed BOTH completion paths and the proxied path's extra storage->copy() consumed a scripted S3FakeTransport response the promotion needed (UploadObjectHygieneTest's transport has a fixed response script). The hazard analysis decided the design: sealing mitigates AST-S3-04 (presigned URL reuse) which exists ONLY on the direct path; the proxied path keeps the frozen classic behavior and zero extra transport calls. Guard: when adding a storage call to a shared code path, ask "which of the paths actually carries the hazard this call mitigates?"
- **Immutable-copy APIs are also transport-cost APIs:** every added copy on a hot path is a full-object transfer on real S3 — the S3FakeTransport's fixed script was the canary; production cost would have been the same lesson at a higher bill.
- **Commands return NEW entity copies — read facts off the RETURNED object:** three integration lanes read `$session->versionId` off the pre-command entity (null) instead of the returned `$completed`; with immutable entities the mutation you're looking for lives in the return value, never in your old reference.
- **The CI feedback loop classified all three defect kinds correctly before any fix:** implementation bug (the transport exhaustion), lane bug ×2 (stale entity, TestResponse API) — the run's failure SIGNATURES (which test class failed, error vs failure, message text) are the classification input; fixing in mixed order without classification is how lane bugs get "fixed" into the app.

## 2026-12-27 — ASSET-S3 S3-M03 (streaming + bounded processing) memory

- **Extending an interface with N implementers requires an implementer ENUMERATION, not a pattern-match:** the atomic update hit 10 known implementers and still missed 3 more — `HarnessDrillTest`'s storage doubles declare `implements \Modules\Asset\...\StorageAdapterInterface` FULLY-QUALIFIED, which the grep pattern "implements StorageAdapterInterface" never matches. The sweep discipline: grep for the interface NAME (unqualified AND fully-qualified), then grep for files that merely REFERENCE it and audit each for a hidden `implements`. A file-load fatal in CI is the cheap detector — but catching it before the round trip is cheaper.
- **`final` classes are composition walls:** test spies that "extend" a final adapter die at file-load (`cannot extend final class`) and the whole suite aborts before any lane reports. The project's own precedent was already there — `CountingStorage` in SealedCompletionTest WRAPS the real adapter (composition + delegate). Inheritance instinct is wrong in this codebase; wrap-and-count is the house style.
- **A brace-balance checker cannot catch "methods outside the class body":** appending methods to a PHP class with `cat >>` landed them AFTER the closing brace — braces still balanced, parse broken, 32 lanes cascaded from ONE file's line 66. Lesson recorded twice over: (a) append-to-class edits need the insertion point verified against the closing brace, not a balance count; (b) when 30+ lanes fail at the same file:line, stop reading lanes — read that LINE.
- **Key-pattern discipline extends to test-authored keys:** a hand-written opaque id of 21 characters fails the frozen 22-char pattern silently at every seam (both adapters share the guard), and 12 lanes die at the pre-flight. When authoring test fixtures from a pattern, COUNT the pattern against the fixture before the first push — or reuse a KNOWN-GOOD key from an existing lane.
- **A deliberate interface change migrates the characterization net with it — and that migration can STRENGTHEN the net:** UploadObjectHygieneTest's frozen remote conversation (PUT,GET,GET,PUT,DELETE) was the CONTRACT of the old whole-body lane; S3-M03's contract is (PUT,HEAD,GET,PUT,DELETE) + streamCalls==1 + the streamed flag — the migrated lane now proves the second whole-body GET is GONE, which the old lane could only assume. Characterization freeze does not mean "never touch the test"; it means "the invariant vocabulary only changes WITH the production contract, and the new vocabulary should be stronger."
- **The in-flight cap closes the indeterminate-size hole the pre-read guard leaves open:** sizeBytes() answering null previously meant "read the whole object, then check strlen" — the post-read defense fired only AFTER the unbounded read. Enforcing the cap DURING the transfer (the counting write callback refusing over-cap chunks) turns "guard before" + "defense after" into "guard before + ABORT during": the worker's bound no longer depends on the HEAD's honesty.
- **The implementer-enumeration discipline turned the interface-extension hazard into a FIRST PASS:** S3-M04's `copy()` extension re-ran the `implements` grep BEFORE the batch (13 files, zero hidden), updated every signature + import in ONE atomic commit via a mechanical script, and the GREEN run passed on its first attempt (vs. S3-M03's five feedback rounds) — the S3-M03 lessons are standing infrastructure now, not one-off fixes.
- **A shared variable is stronger than a shared convention:** hoisting ONE `$contentType` in `promote()` feeds BOTH the object metadata and the ready row — the DB/S3 agreement holds BY CONSTRUCTION; the two cannot drift apart, so the invariant needs no cross-checking test to keep them honest.

## 2026-12-27 — ASSET-S3 S3-M05 (safe package processor) memory

- **The RED phase is also a defect detector — let it fail loudly before "fixing" the fixture:** `testValidFontsPassBothLanes` failed RED in a shape NObody predicted (a VALID font rejected), and the instinct is to edit the new test until it passes. The right move was to read the failure as an assertion about the CODE: the lane used the REAL WOFF2 signature ('wOF2', 0x774F4632) against a magic table that had carried the typo 'wO22' (0x774F3232) since the validator's introduction — every real WOFF2 upload was un-acceptable, and every prior test had stayed green only because the fixtures copied the SAME typo. A TDD lane that disagrees with the table is sometimes the FIRST honest witness of a production bug; aligning the fixture to the (wrong) table would have buried it.
- **Byte-count by eye is not verification — generate, evaluate, simulate:** three hand-written WOFF/WOFF2 inline fixtures were off by exactly one zero byte each (21 vs 20) even after careful writing; they were caught by a Python evaluator that parses the PHP string literals exactly as PHP would (the `\x` escape semantics) and checks every field offset, plus a full Python SIMULATION of the inspector's scan algorithm (same field layouts, same wordings) run against every lane's fixture — 55+ lanes verified offline before the push, and the GREEN run passed first pass with zero CI-feedback rounds. With PHP absent from the sandbox, the evaluator + simulator pair is the batch's pre-push CI.
- **Pure-PHP beats a missing extension:** the runner's frozen extension set (no ext-zip) made `ZipArchive` unavailable — the central-directory format is small enough (EOCD tail scan + 46-byte fixed records) that a ~120-line scan core is a complete, dependency-free substitute, and the CD-only posture is STRENGTHENING not a compromise: every bomb verdict comes from declared sizes BEFORE any inflation.
- **Fixture migration is an honest move when the assertions are constant-relative:** replacing 12-byte stub fonts with 80-byte REAL minimal structures across 11 files carried zero semantic change (every assertion computed `strlen`/`hash` from the constant), yet it upgraded every one of those lanes from "magic prefix only" material to deep-gate-parsable material — the same migration-strengthens-the-net lesson as S3-M03's conversation lane.
- **`new` in initializers keeps DI sites untouched:** `SafePackageInspector $inspector = new SafePackageInspector()` as a constructor default (PHP 8.1+) let the validator grow a collaborator without touching the `new $class()` reflection instantiation in Services or any test constructor — the seam is injectable for tight-cap lanes, invisible to everyone else.

## 2026-12-27 — ASSET-S3 S3-M06 (WOFF2 preview derivative) memory

- **A new table is FIVE manifest surfaces, not one:** the migration itself, the gate's EXPECTED_TABLES, the schema-contract.json (tables + columns + PK/FK/uniques + migration_files + the git blob fingerprint + the three module counters), the static fixtures runner's count assertions, and the architecture inventory lane hardcoding the module-migration count. The S3-M02 batch learned the matrix surfaces; this batch learned the runner + the architecture net — the next schema batch starts from a 5-item checklist, not from CI.
- **CI4 casts refuse NULL, and the refusal masks the real assertion:** `size_bytes => 'integer'` in a model's $casts turns every null-facts row into 'Field is not nullable' — which ARRIVED INSTEAD of the unique-constraint violation the lane was there to see. Nullable facts belong to the entity layer, not the model casts; the house pattern (no auto-timestamps, entity-owned coercion) exists for exactly this.
- **Follow the proven builder pattern exactly, not its spirit:** the staging helper's `db()->insertID()` after each builder insert is the tested idiom; my `insert([...], true)` shortcut broke the asset_id/version_no pairing and the (asset_id, version_no) unique fired in a lane about a DIFFERENT table. When a house pattern exists, copy it verbatim — "the same effect" is where the bugs live.
- **The toolchain-less CI is a design input, not an obstacle:** the work order's "select/pin toolchain" being an owner decision + the runner having no font toolchain pushed the design to a probe-and-report seam (ToolchainUnavailable -> preview-unavailable row) instead of a hard dependency — the pipeline is fully testable with a fake toolchain writing a real minimal WOFF2, and production gets the pinned binary without any code change.
- **The unavailable-row-recovery keeps ONE row for a version+kind:** the UNIQUE (version, kind) key + insert/update split (insert on first attempt, update on retry) gives idempotence, recoverability, and no-duplicate-objects in one constraint — the row is the retry ledger, not just the success record.

## 2026-12-27 — ASSET-S3 S3-M07 (CDN/CORS preview delivery) memory

- **TestResponse::getBody() is NOT the response body:** CI4's TestResponse has no getBody — the `@mixin DOMParser` __call forwards it to DOMParser::getBody() = DOMDocument::saveHTML() — a DOM-NORMALIZED serialization (HTML 4.0 DOCTYPE + <html><body> wrapper + entity escaping). A binary-equality lane MUST read through `$result->response()->getBody()` (the raw accessor); header reads likewise (`->response()->header(...)`). The diff showed a "wrapped body" that was never on the wire — the first byte-equality feature lane in the repo hit it.
- **CI4's placeholder vocabulary is exact:** `(:alphanum)` exists; `(:alphanumeric)` does NOT — an unknown placeholder stays LITERAL in the route regex and every request falls through to the router 404. Route definitions deserve the same constant-vocabulary discipline as class references.
- **setHeader APPENDS multi-value headers over framework presets:** the Response arrives pre-seeded with Cache-Control; a controller setting its own must removeHeader first or TWO policies merge on the wire — the assertion caught 'no-store, ..., immutable'.
- **A tearDown that aborts POISONS other lanes:** the unqualified WRITABLEPATH constant killed teardown BEFORE the table clears; the leaked ready rows then flipped QuarantineRejectPathTest's first-row assertion to 'ready' — a cross-test REGRESSION that looked like a process bug. Rows-first teardown, best-effort file cleanup second — and the file cleanup now goes through the adapter's delete() seam (WRITABLEPATH is not even defined on the test bootstrap; the adapter's fallback owns the real path).
- **The structural allowlist beats prefix checking:** resolving the preview ONLY through the derivative ledger (never through the object store) makes 'no master reachable through the preview path' true BY CONSTRUCTION — no amount of key-guessing reaches a master because masters are not IN the resolvable surface.

## 2026-12-27 — ASSET-S3 S3-M08 (buyer filename + response overrides) memory

- **A contract change migrates the characterization WITH it:** RedeemGrantTest had frozen the old generic filename as an expected string; the S3-M08 filename policy made that expectation wrong BY DESIGN. The frozen test is not sacred — the INVARIANT vocabulary is; updating the expected presentation fact to the new contract (with the pointer comment) is the honest migration, not a test being 'fixed'.
- **The 22-char object-key pattern bit a THIRD batch:** M03 (21 chars), M07 (23-24 chars), M08 (21 chars). The recurring lesson is now a rule: authoring ANY object key in a test means READING the frozen pattern first (`[0-9A-Za-z]{22}`) — counting by eye is how every one of these failed.
- **Two modules can own two fakes with the same name:** Asset's FakeAssetVersionRepository and Delivery's are different classes with different construction semantics (array constructor vs add()); picking the wrong one type-checks (same interface!) and fails only at lookup time. Namespace discipline applies to support doubles, not just production classes.
- **Response overrides belong in the SIGNED query:** S3's response-* params are not advisory — they are part of the canonical querystring; folding them through the existing canonicalQueryString (sorted with the X-Amz-* set) gives both the wire behavior AND the tamper-evidence (a changed override changes the signature) with ~10 lines.

## 2026-12-27 — ASSET-S3 S3-M09 (durable cleanup ledger) memory

- **A schema batch has SIX manifest surfaces, not five:** the M06 batch counted five (gate/schema-contract/fixtures-runner/architecture inventory/truncateMaster) and M09's first CI round failed on the sixth — tests/architecture/MigrationInventoryTest holds its own module-migration count. The rule: grep EVERY count-shaped assertion ('=== 39', '=== 73', 'N module migrations') across tests/ before declaring a migration batch GREEN-ready; the count surfaces do not announce themselves.
- **A test double's due-window must model the LANE, not the production filter:** the FixedClock-pinned consecutive-retry lanes need every PENDING row to be re-selectable across process() calls; a faithful due-window filter in the fake wedges attempts at 1 and the exponential/terminal lanes die. The production filter's semantics belong to the INTEGRATION lane against the real repository — the double exists to model what the unit lane needs, and the modeling decision must be written in the double's docblock.
- **Shared-state wiring in machine lanes:** every command in a lane that stages state (complete -> process) must receive the SAME repository instances — fresh instances per command are AssetNotFound waiting to happen, and the try/catch that tolerates "the machine outcome" silently converts it into a no-capture run. The S3-M05 SafePackageRejectionTest's shared-instance properties are the template.
- **Redaction belongs at the ENTRY POINTS, not just the storage of the value:** the URL-redaction lane passes only when the processor's failure path AND the repository's enqueue BOTH collapse URL-shaped tokens before persistence — a single-side redaction leaves the other entry as the leak.
- **The migration blob fingerprint convention is asymmetric:** the migration_files LIST is alphabetical; the migration_blob_sha1 MAP appends recent migrations at the END. Re-sorting the map (a "tidy" reflex) produces a 10-line noise diff in a review-critical file — follow each surface's own convention.

## 2026-12-27 — ASSET-S3 S3-M10 (the local proof venue) memory

- **A real wire catches what a scripted transport never would:** the curl-18 HEAD defect (CURLOPT_POSTFIELDS even with an EMPTY string = POST-shaped response expectations; the S3 HEAD answer carries Content-Length with no body) survived M03's whole streaming rework and its unit lanes — because the scripted transport faithfully answered what cURL would have received, not what cURL would have DONE with it. The reference server's first real-wire HEAD exposed it in one run. Lesson: protocol seams that have only ever seen fakes are UNVERIFIED, however green.
- **The independence of the verifier IS the proof:** the reference server deliberately re-derives SigV4 from the AWS spec rather than importing S3SigV4Signer — a shared implementation would prove nothing (any signer bug would verify itself). This is the cross-implementation vector-check principle (the signer's own Python-vector evidence) extended to a whole wire protocol.
- **The PHP built-in server has NO cross-request userland state:** the router re-executes per request, so a "server with storage" is a FILE-BACKED store (lock-guarded), not a static array. And `tempnam` CREATES the file — a marker file that must start ABSENT needs an explicit unlink after the name is reserved.
- **`proc_open` with an env array REPLACES the whole child environment:** merge `getenv()` first or the child loses PATH and everything else; the S3_PROOF_* overrides then ride the merged set — one environment array is the single source of truth between the test and the server.
- **The honest venue decision under a registry blocker:** when the named venue (MinIO) is externally blocked, the deliverable is the strongest venue that IS available, with the blocked one recorded as a register item cross-referencing the existing blocker — never a false claim, never a silent substitution.

## 2026-12-28 — ASSET-S3 S3-M11 (the real-wire streaming proof) memory

- **A real wire catches what a scripted transport never would — and this time the lane was dead, not just malformed:** readToStream() sent the transport a bare URI (no scheme://host) with UNSIGNED headers — curl 3 on every call, in production too (localReadablePath()'s materialization included). The mock transport accepted the shape because the fake asserted the CONTRACT, not the wire. The M05/M10 pattern is now a rule: every storage-seam contract needs at least one real-HTTP lane before it ships.
- **A defect class hides in the UNFIXED twin:** the M10 HEAD-posture fix (empty body never rides POSTFIELDS + NOBODY for HEAD) landed in send() only — sendToStream() kept the raw posture. When a fix touches ONE of two parallel code paths, grep the sibling paths before declaring the defect closed.
- **Posture evidence needs a server-side journal, not client-side introspection:** the only honest way to prove "no POSTFIELDS on the empty-body GET" is to record what the wire actually carried (method/uri/content-length/body-bytes) server-side and assert against it — never to inspect the client's option array.

## 2026-12-28 — ASSET-S3 S3-M12 (the orphan reconciliation) memory

- **A nullable column in a CI4 model's `casts` MUST be declared `'?type'`:** the strict DataCaster throws `InvalidArgumentException: Field is not nullable, but null was passed` on a plain 'integer' cast receiving null — and the exception dies silently inside the model's insert path, surfacing only as a downstream re-read failure. Declare nullable casts `'?integer'`, and never swallow a caught insert failure without carrying its message forward.
- **A CAS guard must test the NEXT state, not the EXPECTED one:** `updateWhenStatus(id, $expected, $next)` — the expected is the row's CURRENT status; failing "when $expected === READY" never fires at the promotion (the expected there is VALIDATED). The promotion CAS is identified by `$next->status === READY`.
- **A state marker must move only the state it owns:** markReferenced moving ONLY pending rows is a design decision (the reconciler->processor delete race belongs to the processor's pre-delete re-check, never to a ledger rewrite) — test the marker's own semantics, not the whole race in one lane.
- **The final fakes are final:** repo test-support doubles are declared `final` by convention — compose DELEGATORS that implement the interface and forward, never subclasses.

## 2026-12-28 — ASSET-S3 S3-M13 (the package hardening) memory

- **AssetVersion::promoteKey accepts ONLY a quarantine-staging source key** — a fixture that stages a private-master key and then promotes dies as "Only a quarantined key can be promoted to a final root." Stage the quarantine key first, promote to the final key; non-ready variants keep the staging key.
- **A containment helper must never mkdir the file's own basename** — iterate the PARENT chain only, or file_put_contents dies as "Is a directory".
- **The ZIP spec's CRC-32 covers the UNCOMPRESSED data** — a deflate fixture that crc32()s the compressed bytes fails the extractor's (correct) verification. The M05 builder's stored-entry defaults (crc/uncompSize from the content) are right ONLY for method 0.
- **A callback-shaped extraction contract makes the finally-cleanup structural** — the workspace lifetime equals the consumer call, so "always removed" is a language guarantee rather than a discipline.
- **A timeout lane is proven with a REAL fake executable** (bash + sleep + SIGKILL) — observable process facts, not mocked shapes.

## 2026-12-28 — ASSET-S3 S3-M14 (the preview CDN correctness) memory

- **A CORS-decision answer without Vary: Origin is a cache-poisoning bug, not a style issue:** the exact exposure is provable with a Vary-aware cache double — pre-fix, the URI-only key reuses Origin A's entry for Origin B (A's ACAO leaks); post-fix, the Vary participant keys the entry and B misses. The directive belongs on the allowed AND denied lanes alike (the answer varies by Origin either way).
- **CI4's FeatureTestTrait leaks response headers across lanes in the phpunit process:** the shared response service survives simulated requests — the TestCase's resetSingle isolation pattern (authorizer/actorContext/renderer before it) must cover response too. Any lane asserting a LATER response's headers will otherwise read an EARLIER lane's leak.
- **CI4 header values can be ARRAYS:** the framework's default Cache-Control (['no-store', 'max-age=0', 'no-cache']) rides as an array — a test asserting rendered header values must render both shapes or die on "Array to string conversion".

## 2026-12-28 — ASSET-S3 S3-M15 (the durable cleanup e2e) memory

- **A stale pre-completion session snapshot has a null version id:** the initiate-time entity predates the completion that writes it — re-read the row after any state-advancing command before dereferencing its links.
- **A claim/lease needs no vendor features:** a single-row CAS UPDATE (`WHERE id AND next_attempt_at <= now AND status IN (pending, claimed)`) IS the coordination — the row-lock does the work on MySQL, MariaDB, and SQLite alike; the lease rides an existing column (next_attempt_at) and the crashed-worker recovery is the same CAS on the expired lease. SKIP LOCKED was never needed.
- **"No delete without durable intent" is proven by the empty DATABASE ledger, not by the throwing double's silence:** the capture ATTEMPT still happens (and the double records it) — the honest assertion is that nothing persisted.
- **A concurrency lane must prove the race directly (phase 1: A wins the CAS, B loses) and the sequential no-double-processing separately (phase 2):** sequential processors never contend — asserting contention there proves only a wrong mental model.
- **The 22-char opaque id bit me again (S3-M11, S3-M15):** fixture keys must carry EXACTLY 22 [0-9A-Za-z] id characters or ObjectKey rejects them mid-lane.

- **A nonzero exit code is not causal evidence (HARN-11 T06):** the negative control could not distinguish a 124-timeout, a 137-signal, a 125-invocation failure and the genuine dependency-gate error — `[ "$RC" -ne 0 ] || fail` passes on ALL of them. Every bounded-invocation verdict needs a classifier over STATE evidence, never the exit code; the timeout differential fixture (only exit 124 -> exit 1 changed) is the cleanest way to prove the blocker is exactly the field under test.
- **The unconditional `data = load(d)` pre-load broke the pure CLI surface (HARN-11 T06):** argparse globals run BEFORE subcommand dispatch, and any pre-loaded state (manifest required) poisons a `--no-record`/stdin surface — guard the load per-command (`if cmd != X or not flag`).
- **The GitHub Actions `head_sha` filter wants the FULL SHA (HARN-11 T06):** a short sha silently matches nothing — 10 minutes of "no runs visible yet" was a query bug, not a missing CI run; poll with `git rev-parse HEAD`.
- **Green-plus-artifact-inspection stays mandatory even after a first-try pass:** this batch's artifact (18043829075) was clean — but the previous batch caught its registry-field defect exactly here; skipping the inspection forfeits the only place evidence defects surface.

- **Audit-pack evidence tables refresh differently than narrative records (Wave A):** the CSV `ci_run`/evidence columns are living data — refresh them to the current code-carrying run (the full suite re-executed green there); narrative audit blocks are history — append SUPERSEDED markers, never rewrite. Mixed handling by file type, driven by §13.9's own wording.
- **A status table row is not a historical record until it is false:** MODULE-EVIDENCE.csv's Engagement MISSING row was drift (the activation batch's retroactive reconciliation fixed the ledger books but missed the CSV row) — the §13.9 corrective lens: sweep EVERY book that cites module states, not only the ledgers; the architecture guard (EngagementAuditDocsConsistencyTest) is the drift lock — pre-verify its assertions against every planned doc change before pushing.
- **First-hand counts beat upstream numbers (Wave A):** the uploaded re-audit said Engagement 76 files/13 tests; the tree says 58 files/13 test-path files — record the counting basis explicitly (module-root files vs tree-wide) instead of silently carrying either number.

## Session 2026-12-28 (DOCS-AUDIT-SYNC Phase 1): the synchronizer's own engineering lessons

- **A `workflow_run`-triggered reader sees its own runs in every per-SHA listing:** the synchronizer's own runs carry the source workflow's head_sha — self-register it as a CONSUMER in the workflow registry (never a trigger-list member: no recursion) or every sync pass drowns in its own UNMAPPED_WORKFLOW noise.
- **GitHub job logs echo RUN COMMANDS, never step names:** `##[group]` markers belong to runner-internal steps; a log parser must key its state machine on command markers (`vendor/bin/phpunit --testsuite Security`) with the structured jobs/steps API as the authoritative MISSING_STEP source — the log is diagnostic, metadata is truth.
- **push-triggered Actions runs are created at push time, not at completion:** by the time ANY workflow completes, all push-triggered runs for that SHA already exist — so an applicable-but-absent run is genuinely MISSING, never "maybe not created yet" (the lag case only exists for dispatch-triggered runs).
- **Redaction must live at the report boundary, not just at collection:** a raw excerpt planted anywhere upstream (index logs, findings) reaches the artifact unless every string is re-redacted at write time — the AT-034 lane caught exactly this leak in ACTIONS-EVIDENCE-INDEX.json during the live smoke.
- **The documentation map's target validation universe is the whole tree:** coverage roots (§9.4) and document targets are different sets — README.md and the canonical ledgers sit outside `docs/audit|plans|runbooks|external|history`; validating targets against the coverage list fabricates MISSING_DOCUMENT_TARGET findings.
- **A bash `case` glob crosses slashes (`docs/*` matches nested paths) but GitHub path filters do not:** the python mirror had to use bash-case semantics (`*` -> `.*`) for the detector allowlist and `**/`-aware semantics for workflow path rules — two translators, one file, both unit-locked so they can never drift from the YAML they mirror.


## Session 2026-12-28 (Wave B launch): pre-Wave-B closure verified + the P0 domain-gap discovery

- **Session continuation recovery executed first:** the prior session ended with the DOCS-AUDIT-SYNC Phase 1 closure push `a34d23a` unverified. This session re-verified it zero-assumption, first-hand: CI run **52304275169** (CI lane — docs-only: cheap detector green, expensive suites skipped by design) SUCCESS + Docs Audit Sync run **52304340436** SUCCESS. The earlier HARN-11 T06 closure push `6b08565` pair (52287151418/52287151428) was already confirmed in the DOCS-AUDIT-SYNC plan commit (c8f8d3b). GitHub API lesson re-applied: the `head_sha` filter needs the FULL SHA from `git rev-parse HEAD`, and the unauthenticated API rate-limits — authenticate with the token from the git remote URL, never print it.
- **Wave B go received** ("update memory dan run wave B" — this session). Wave B = the §13.10 P0 shared-domain gap discovery wave: Localization/FX, Tax/Compliance, Services Marketplace escrow, Support/Dispute, Marketing commission-attribution, MOM-00 + the financial consistency/schema-contract re-run. Executed as a read-only discovery batch; deliverable `docs/audit/WAVE-B-P0-DOMAIN-GAP-DISCOVERY.md` + the master inventory §8 append-only block + plan `docs/plans/2026-12-28-audit-wave-b-p0-domain-gaps.md`.
- **Key Wave B findings (first-hand sweeps at `a34d23a`):** FX persistence ZERO (SupportedCurrencies' scope guard is the honest boundary; defaultCurrency settings key = TBD DEC-008 default 'USD'); tax/vat/ppn/invoice = the Taxonomy* prefix only; Services Marketplace zero genuine hits ("FINAL milestone" comments + a `gIg` substring inside `assertStringNotContainsStringIgnoringCase` were the false positives); Support/Dispute = exactly one terminal OrderStatus + `markDisputed` + webhook record-only (the PayPal map covers ONLY PAYMENT.CAPTURE.* — no dispute events) + the License issuance gate, and NO freeze primitive exists (consistent with the escrow absence); **the Finance commission engine EXISTS** (FIN-001/002 commission_rules + currency-scoped fallback resolution + order-time commission_config_snapshot + double-entry + refund adjustment; DEC-010 TBD fee=0 posture) — so the Marketing gap is the ATTRIBUTION half, never a second money engine; MOM-00 mapping half closed (Settings = catalog/service plane only; `\bseller` = one comment, no seller columns anywhere).
- **Wave A phrasing artifacts corrected append-only:** the "utm → view form fields only" line was an `inputmode` substring artifact (zero genuine UTM surface); the "PayPal dispute-status vocabulary" line overstated the webhook map (no dispute events are mapped).
- **Lessons (new this wave):** (1) keyword-sweep conclusions need a content-level false-positive pass before they enter an inventory — `inputmode`, `payoutMethod`, `outManual`, `WithoutManage` and `gIg` all contain case-insensitive `utm`/`gig` substrings; (2) a "domain missing" claim and a "primitive exists" claim must name the EXACT primitive (the commission engine exists while the attribution half does not — the master inventory row 12 now splits them); (3) the schema-contract matrix can be genuinely re-run at a docs-only audit HEAD via workflow_dispatch (the FIN-CP02 §5.3 precedent) — path-triggered green plus dispatch green plus the code-identity diff is the honest triple for a docs-only batch; (4) local PHP stays unavailable — CI remains the sole executor and the code-identity argument (`git diff --name-only` between audit HEAD and last code-carrying HEAD) is the standard, always-proven, never-assumed bridge for financial-consistency evidence.
- **Standing HOLD (unchanged):** HARN-09 runtime OPEN/owner-blocked (HARN-10 registry secrets `QUAY_USERNAME`/`QUAY_TOKEN` or runbook §5 evidence pack); 11 OPEN owner decisions stay owner-controlled (DEC-008/009/010/011/012/013/014, DEC-IDR-PAYMENT-ROUTE + domain policies); PV-01..11 owner-controlled. Next: Wave C/D remain sequenced per §13.10; implementation of any P0 domain is a separate code-carrying batch class behind its owner decision set.

## Session 2026-12-28 (Waves C+D loop): the §13.10 wave sequence COMPLETE

- The user's "lanjut wave C-D loop" executed as ONE batch (plan docs/plans/2026-12-28-audit-waves-c-d-loop.md): Waves C and D both closed agent-side at `e58ad96` — with §13.10 A/B/C/D now ALL closed, the wave sequence is complete; every implementation lane from here is owner-decision-gated code-carrying work.
- **Wave C findings (first-hand):** Integration Hub + Developer/Public API NO-ROOT CONFIRMED with the only primitives precisely bounded (the payment-scoped PayPal verifyWebhook lane; the Identity auth-route ratelimit filter — zero /api/ segments across all 19 route files). Operations inventory CLOSED: 23 spark commands, 13 Tasks.php scheduler entries, healthz basic-ok, 7 runbooks, queue tables PROVISIONED-BUT-UNUSED (the notification lane uses its own outbox_events transactional outbox; the asset pipeline a DB state queue) — gaps: deep readiness, DLQ inspection/replay with RBAC, scheduler heartbeat, metrics/alerting, safe maintenance/drain (PV-10 owner lane).
- **A real catch this wave — runbook count drift:** README.md/DEPLOYMENT.md still carried the pre-ASSET-S3 gate numbers (31 files/18 namespaces; 64 tables/81 FK/109 unique) — six schema batches had passed with the runbooks outside every count-resync surface. Remediated in-batch from the first-hand CI log of the code-carrying run (48 files/19 namespaces; Schema: 75 tables/102 FK/137 unique — run 52302164658, tests job 161751581312). **Lesson: runbook prose counts need an explicit refresh rule at every schema-carrying batch closure (or a refresh-from-last-code-carrying-CI-log step); the seven-surface resync never covered them.**
- **Wave D findings (first-hand):** Content NO-ROOT at content level (every 'article' = the HTML element; 'editorial' = a placeholder); Automation NO-ROOT with the substrate bounded (33 domain events across 11 modules + the outbox/template delivery lane); the deeper-audit lanes delivered as coverage snapshots (AnalyticsRules NAME_MAP taxonomy; PageRequest clamps; 12 Catalog cache bump sites; the negative-path baselines Cart 51/13, Checkout 79/17, Order 56/10, License 79/25, Delivery 49/20 + the 9-file mysql-concurrency suite) — snapshots with named gaps, never full-matrix claims.
- **Evidence chain:** baseline e58ad96 pair verified (CI 52308504751 + Docs Sync 52308577217); CI log extraction done authenticated (full-SHA + token-from-remote discipline); the Wave B matrix dispatch 52307914192 stands as the schema evidence (migration set unchanged, proven by diff).
- **Standing HOLD unchanged:** HARN-09 runtime OPEN/owner-blocked (registry secrets/runbook §5); the owner decision register (DEC-008..014, DEC-IDR-PAYMENT-ROUTE, integration/API/editorial/automation policies, PV-01..11) gates every implementation lane. The next agent-side options: per-module deeper-audit continuations, or implementation batches behind ratified decisions.

## Session 2026-12-28 (PM-AUD-01): the per-module deep-audit series opened (Cart/Checkout/Order)

- **Session continuation recovery executed first:** the Waves C+D final push `5b13798` CI pair had never been recorded as verified — this session re-verified it zero-assumption, first-hand: CI **52310071277** (docs-only lane: detector + summary green, PHP matrix skipped by design) + Docs Audit Sync **52310127321** SUCCESS. The §13.10 wave sequence (A/B/C/D) is now fully closure-verified.
- **The work order:** "audit permodul lanjutan sebelum implementasi" — the per-module deeper-audit continuation BEFORE implementation. With the wave sequence complete, the standing per-module work items are the master inventory §2 rows Wave D left as coverage snapshots. **Batch PM-AUD-01 = the money-path pre-payment trio** (Cart row 10, Checkout row 13, Order row 14): plan + deliverable (docs/audit/PER-MODULE/PM-AUD-01-CART-CHECKOUT-ORDER.md, the series' first installment) + master inventory §10 append + ledgers; read-only, zero code paths.
- **The deep-read discipline that produced the findings:** every route → validation → command → invariant → repository → migration → test mapping read first-hand (31+37+48 module files); the Wave D baseline re-counted (51/79/56 test methods — first-hand match); the mysql-concurrency suite membership mapped against the trio (this is where the real gap lives); the scheduler registrations verified in Tasks.php. A "full-matrix audit" is exactly this plus the file:line evidence record.
- **The shared defect class discovered (the batch's key insight):** the money-CREATION lanes are all "UNIQUE-constraint fail-closed instead of race-atomic graceful path" — cart upsert (stale-read read-modify-write; lost-update merges + first-add collision), order placement (check-then-insert replay; parallel loser gets the raw error). Correctness is constraint-protected in every case (never a second order, never a duplicate row — the constraint is the hard floor); the exposures are buyer-visible generic errors and merge-semantics losses on single-user surfaces. Money impact: zero (Cart stores no prices; Checkout re-prices live; the confirm-time coupon re-evaluation neutralizes the coupon-write staleness). **The honest boundary: the constraint-protected claim is NOT the same as the proven-atomic claim — and the mysql-concurrency suite covers NONE of the trio's creation lanes** (it covers every money-POST-confirm lane: settlement/refund/payout/expiry×settlement). PM1-COV-01 records exactly that asymmetry.
- **Lessons (new this batch):** (1) a deep audit's highest-value question per module is "which of this module's lanes have REAL-DB concurrency evidence and which only have construction arguments" — the suite-membership check is a five-minute query that precisely bounds the evidence gap; (2) the trio's positive architecture held end-to-end under the full read (no stored prices anywhere, conditional CAS everywhere, atomic boundaries with outbox+audit inside) — the found defects are all in the same narrow class, which is itself evidence the discipline generalizes; (3) check-then-insert around a UNIQUE key needs the duplicate-key→typed-replay translation to degrade gracefully (the same pattern the Payment module already uses for its idempotency anchors); (4) per-module audits sequence best money-path-first when the goal is pre-implementation confidence — the P0-domain implementations (FX, tax, escrow) will all land ON this trio's seams.
- **Standing HOLD (unchanged):** HARN-09 runtime OPEN/owner-blocked (HARN-10 registry secrets QUAY_USERNAME/QUAY_TOKEN or runbook §5 evidence pack); the owner decision register (DEC-008/009/010/011/012/013/014, DEC-IDR-PAYMENT-ROUTE + domain policies) still gates every implementation lane; PV-01..11 owner-controlled. Next agent-side options: PM1-REM-01 (the one-batch remediation: conditional upsert + duplicate-key replay translation + the three new mysql-concurrency lanes) or PM-AUD-02 (License + Delivery rows 18/19).

## Session 2026-12-28 (PM1-REM-01): the money-creation lane remediation — TDD through CI, the first code-carrying batch since e39cff6

- **The work order:** "lanjut eksekusi" — the queue's next item per the recorded remediation sequencing (PM-AUD-01 §5.1 + master inventory §10): PM1-REM-01 before PM-AUD-02. Batch-start continuation recovery: the PM-AUD-01 closure-note push `f5e419d`'s own lanes verified first-hand (CI 52312304494 + Docs Audit Sync 52312381198) — the standing recovery pattern held.
- **The deepest lesson (CI4's two failure shapes):** a failed statement INSIDE a transaction is swallowed by BaseConnection when transException is off — production's default — surfacing only as insertID 0 + a flagged transStatus (the throwing shape is the transException lanes: phpunit's TestCase turns it on, so the TEST lane and the CHILD/production lane see DIFFERENT exceptions for the same race). Every catch-inside-a-boundary contract written from test evidence alone is therefore WRONG in production: the cart convergence and the PlaceOrder translation both carry the two arms (thrown duplicate → classifier; silent → insertID-0 / TransactionFailure + verify-by-re-read). The SettlePaymentSucceeded (7a) transStatus check was the in-repo precedent — read it BEFORE writing transaction catch arms.
- **The transStatus poison discipline:** a failed statement also flags the boundary's status so its own transComplete would roll back — the convergence path never rides the poisoned boundary: rollback, fresh transStart + resetTransStatus (depth-0 only — the AtomicTransaction's own guard).
- **TDD through the CI executor:** RED must be observed on the runner before GREEN is pushed (run 52317701890: exactly the six intended failures). The first RED push carried a test bug (a constant defined in the test class referenced from the double's scope) — the run showed 5/6 + the unintended error; the honest move is fix-and-re-observe, never "the other five prove it". Also: the MysqlConcurrency step runs only AFTER Tests passes, so the mysql lanes' RED is unobservable in a RED push — record that boundary honestly (their GREEN is their proof).
- **CI feedback rounds are cheap and each is one root cause:** r1 = staging width (Shield username varchar(30); 'conc-' + 25 = 30 — the house pattern), r2 = the teardown table list (the F-06 lesson RE-LEARNED: every table a lane writes joins cleanConcurrencyTables child-first, or the first teardown FK poisons all 42 lanes), r3 = the outbox payload never carries the public order number — the aggregate_id IS the key. Three rounds, three single-root fixes, zero implementation-code changes after the GREEN push.
- **The X2 lane shape recorded for future confirm-racing lanes:** the child drives the REAL ConfirmCheckout through the module's own factory with ActorContextFactory::forUserId + Services::injectMock('actorContext') (the payout-request precedent), the parent stages the FK-complete catalog chain + the Shield buyer group + the expiring session with one snapshot item; the sweep child mirrors the CLI command's loop over the real repository (the sweep has no application seam — BaseCommand only), restricted to initiated-at-scan rows so the "exactly one winner" XOR is airtight.
- **Standing HOLD (unchanged):** HARN-09 runtime OPEN/owner-blocked (HARN-10 registry secrets or the runbook §5 evidence pack); the owner decision register (DEC-008/009/010/011/012/013/014 + DEC-IDR-PAYMENT-ROUTE + domain policies) still gates every P0-domain implementation lane; PV-01..11 owner-controlled. Next agent-side batch per the recorded sequencing: PM-AUD-02 (License + Delivery, rows 18/19); then rows 2/3/4/25 → 1/7/11/23/27 → 15/16 LAST.

## Session 2026-12-28 (PM-AUD-02): the per-module deep-audit series' second installment (License + Delivery)

- **The work order:** "lanjut" — the recorded sequencing's next installment after PM1-REM-01 (PM-AUD-01 §5.2: the fulfillment pair rows 18/19). Batch-start recovery: the PM1-REM-01 closure-note push `bacba97`'s own lanes had been verified at the prior session's close (CI 52328245743 + Sync 52328325062) — the standing recovery pattern held.
- **The pair's key insight (the defect class mirrors one lane later):** the fulfillment lanes carry the SAME two classes PM1-REM-01 just closed on the creation lanes — check-then-insert around UNIQUE anchors (the issuance's per-item order_item_id; the template name/slug) and guard-then-unconditional-write status lanes (the entitlement transitions). The audit therefore lands with its remediation ALREADY PATTERNED: PM2-REM-01 rides the PM1-REM-01 shapes (the two-shape duplicate translation, the conditional predicate + verdict, the sweep verdict check). The pair's security backbone (bearer-credential discipline, conditional-CAS redemption, invariant-8 scoping, denied-before-throw) held end-to-end under the full read.
- **The outbox claim boundary (the session's sharpest lesson):** OUT-001's atomic claim-with-lease makes the order.paid replay single-winner per EVENT — but the manual `spark license:issue-entitlements` retry overlaps it freely; claim-with-lease protects event-vs-event, NEVER event-vs-manual. Whenever a module has BOTH a scheduled driver and a manual retry, the retry IS the race surface, and the idempotency pre-check alone is not the graceful path.
- **The attempt-limit judgment (evidence gap, not defect):** the count-then-grant 24h window can overshoot by the racing-writer count — an anti-abuse control's race tolerance is an OWNER decision, not an agent assumption; the audit records the unproven lane (PM2-DEL-02) and leaves exactness-vs-tolerance to the register.
- **The counting discipline note:** the Wave D baselines (79/49) matched first-hand by method count; the negative-flavored re-counts (30/21) diverge slightly from the Wave D snapshot (25/20) purely by flavor-word set — record the counting basis (grep set) with the number, never silently carry either.
- **Standing HOLD (unchanged):** HARN-09 runtime OPEN/owner-blocked (HARN-10 registry secrets or the runbook §5 evidence pack); the owner decision register (DEC-012 refund-revocation policy, DEC-013 usage-limit semantics, + the earlier TBDs) still gates every implementation lane; PV-01..11 owner-controlled. Next agent-side options: PM2-REM-01 (the patterned remediation batch) or the series' next rows (2/3/4/25).

## Session 2026-12-28 (PM2-REM-01): the fulfillment-lane remediation — the batch's own lane surfaced a P1 the audit missed

- **The work order:** "lanjutkan task terakhir" after a git-sync detour (the SSH key is now passphrase-less — `git fetch/push` work straight from `~/.ssh/id_ed25519` with an empty agent; no `gh`, no `GITHUB_TOKEN`, no local PHP on this box). The session resumed the batch at its r4 observation: CI 52347174347 @ `36d4145` RED (Tests exit 2) → r5 `bb5874a` (Tests + Security green, MysqlConcurrency exit 1) → r6 `add788b` → **CI 52358659589 SUCCESS + Docs Audit Sync 52359592704 SUCCESS** → the closure push (ledger row + master inventory §10.3 + PM-AUD-02 §7 + PROGRESS row).
- **The batch's sharpest lesson (PM2-LIC-04, P1, lane-discovered at r4):** `$row + ['k' => decode($row['k'])]` NEVER decodes — PHP array union keeps the left key. `OrderSnapshotQuery` shipped that shape, so every REAL consumer of the frozen seam got raw JSON text, `LicenseSnapshot::fromOrderItem` skipped every item, and the whole post-paid issuance path (order.paid replay + manual spark retry) was a silent no-op (granted 0, nothing failed). No unit lane could see it: the fakes hand the decoded array directly. Rule: a decode-on-read projection needs a REAL-DB pin (`OrderSnapshotQueryDecodesItemPayloadsTest`), and a real-DB concurrency lane is an AUDIT INSTRUMENT — it found in one CI round what the full-matrix read missed.
- **CI access without a token (this box's reality):** the anonymous Actions API reads runs, jobs, step verdicts and check-run annotations for this repo (60 req/h) — enough to see WHICH step died and the exit code (PHPUnit 10+: 1 = failures, 2 = errors) — but job logs are admin-only (403) and artifacts 401. Rounds r5/r6 were therefore root-caused from the diff and recorded as "the next run is the observation"; both flipped exactly as read. To restore first-hand log reads the owner must export a repo-scoped PAT (`GITHUB_TOKEN`) in the shell — ask once, never write it to any file.
- **The fixture-copy trap (r5):** `OrderSnapshotQueryDecodesItemPayloadsTest` was copied from the conditional-write sibling and renumbered one id up (order 2 / item 102 / product 202 …) but both test methods still read `orderWithItems(1)` → null → one failure + one `null->items` error. Rule: renumber the fixture, renumber the reads; grep the test for every literal id the fixture seeds.
- **The expected-value trap (r6):** the issuance lane asserted `array_sum([granted A, granted B]) === 1` because the scenario phrase was "exactly one writer grants the batch" — but `issue()` COUNTS ENTITLEMENTS (two-item order → the winner returns 2, the loser 0). Rule: derive every expected value from the command's return contract (read the docblock/return path), then assert the scenario fact separately (`assertCount(1, array_filter(..., fn ($g) => $g > 0))`). It surfaced only once the r4 decode fix made the issuance path actually run on MySQL — a RED that hides behind an upstream RED.
- **PHP namespace lesson #3 (r1, carried):** `catch (RuntimeException …)` UNQUALIFIED inside `Modules\License\Application\Commands` resolves to a nonexistent namespaced class and matches NOTHING — CI4's `DatabaseException extends RuntimeException` made the first arm work while the second silently never engaged, and the racing double's global exception escaped with the boundary open (poisoning every later test on the shared connection). The leading backslash is mandatory.
- **Standing HOLD (unchanged):** HARN-09 runtime OPEN/owner-blocked (HARN-10 registry secrets or the runbook §5 evidence pack); the owner decision register (DEC-008..014 + DEC-IDR-PAYMENT-ROUTE + domain policies) still gates every P0-domain implementation lane; PV-01..11 owner-controlled; the attempt-limit count-then-grant overshoot (PM2-DEL-02's second half) is an OWNER-tolerance decision, deliberately not closed. Next per the recorded sequencing: the per-module series' deeper rows 2/3/4/25 (Catalog, Search, Engagement, Analytics) → 1/7/11/23/27 → 15/16 LAST. The closure push's own lanes: verify at the next session's continuation recovery.

## Session 2026-12-28 (the local RED-first mandate + the user-space toolchain)

- **USER standing rule (verbatim intent, MANDATORY — supersedes the WAV-01 "never execute tests in authoring env" posture, which was a sandbox limitation, never a preference): "update mandatory agar test red dilakukan lokal first, jika infrastruktur tidak ada usahakan download atau install."** Every TDD lane's RED is OBSERVED LOCALLY before any push (the targeted `--filter` run of the new lanes first, the full Tests suite before the RED push); GREEN is observed locally before the GREEN push; CI is the CONFIRMATION — the second observation — never the executor. If the box lacks PHP/Composer/MySQL, install them FIRST (no root needed — the recipe below), before the first RED test is written; never fall back to "TDD through the CI executor" while a user-space install is possible. Every batch plan's Method line reads "RED observed locally first; CI confirms". The r5/r6 rounds of PM2-REM-01 (root-caused blind from diffs because the job logs are admin-only) are the exact cost this rule removes.
- **The user-space toolchain on this box (no sudo; everything under `/home/vibe-dev/.local`, installed 2026-12-28):** PHP 8.4.28 = the ondrej PPA .debs (`cli common opcache readline mbstring intl xml curl sqlite3 zip mysql gd` + `libzip4t64` from the Ubuntu archive) unpacked with `dpkg-deb -x` into `~/.local/php84`, every SHA256 verified against the PPA's Packages index; the wrapper `~/.local/bin/php` sets `LD_LIBRARY_PATH=~/.local/php84/usr/lib/x86_64-linux-gnu` and loads `~/.local/php84/etc/php.ini` (extension_dir + explicit `extension=` lines — pdo before pdo_*, mysqlnd before mysqli/pdo_mysql, **phar is a shared .so here and composer dies without it**; memory_limit=-1; UTC). The static-php-cli build (dl.static-php.dev) was tried first and REJECTED: its common build has NO `intl` (composer.json requires ext-intl). composer 2.11.4 = `~/.local/bin/composer.phar` + the wrapper `~/.local/bin/composer`; `composer install --no-interaction --no-progress --prefer-dist` → vendor/ (gitignored). MySQL 8.4.10 = the dev.mysql.com minimal tarball (MD5 verified) at `~/.local/mysql84`; `~/.local/bin/mysql84-start` (initialize-if-needed, daemonized on **127.0.0.1:3307**, socket /tmp/mysql84.sock, mysqlx off, creates `fontmarket_local`) / `~/.local/bin/mysql84-stop`; Ubuntu 24.04 ships libaio as `libaio.so.1t64`, so the soname symlink `~/.local/mysql84/lib/libaio.so.1` is required. The gitignored `.env` (mirroring CI's) points the default group at 127.0.0.1:3307 / fontmarket_local / root / no password; the schema lands via `php spark migrate --all` (75 tables). `~/.local/bin` is on PATH for login shells via ~/.profile; the tool shell needs `export PATH=/home/vibe-dev/.local/bin:$PATH` per command. **Env vars with dots (`database.default.port=…`) do NOT survive the tool shell** — use the .env file.
- **The local commands (the RED-first loop):** `export PATH=/home/vibe-dev/.local/bin:$PATH PHPRC=/home/vibe-dev/.local/php84/etc` (PHPRC so the mysql lanes' CHILD processes — spawned through the RAW `PHP_BINARY` without `-c` — boot with the same extensions as the parent; `MysqlLane::childEnv()` now passes PHPRC/LD_LIBRARY_PATH through, a no-op on CI); targeted lane `php vendor/bin/phpunit --colors=never --filter <TestClass>` (~1 s); `php vendor/bin/phpunit --colors=never --testsuite Tests`; `--testsuite Security`; the mysql lanes: `~/.local/bin/mysql84-start && FONTMARKET_MYSQL_HOST=127.0.0.1 FONTMARKET_MYSQL_PORT=3307 FONTMARKET_MYSQL_DB=fontmarket_local FONTMARKET_MYSQL_USER=root FONTMARKET_MYSQL_PASSWORD= php vendor/bin/phpunit --testsuite MysqlConcurrency`.
- **The shared-SQLite rule (learned the hard way this session):** NEVER run two phpunit processes at once on this checkout — the Tests lanes share ONE file (`writable/test-db.sqlite`), and a second process's regressAll/truncateMaster corrupts it mid-run ("database disk image is malformed" — 1841 errors in the first local run). Recovery: `rm writable/test-db.sqlite`, re-run solo. Targeted runs and the full suite are strictly sequential.
- **First local baselines (HEAD `129b7c0` + the childEnv passthrough, all first-hand on this box, 2026-12-28):** Tests 2167 / 9781 assertions + 45 env-skips (8m27s) · Security 260 / 834 (1m37s) · MysqlConcurrency 45 / 2504 on MySQL 8.4.10 (1m29s) — the same counts the CI runner reports, now readable without a token. The first mysql attempt failed 44/45 with the children dying inside the mbstring polyfill: the raw `PHP_BINARY` without an ini boots extension-less — the PHPRC passthrough above is the fix.
- **Next task PREPARED (not executed):** `docs/plans/2026-12-28-per-module-audit-03-catalog-search.md` — PM-AUD-03 = Catalog + Search (the recorded rows 2/3, split by coupling; Search owns no table, it is a FULLTEXT read projection over Catalog's products) with PM-AUD-04 = Engagement + Analytics pre-inventoried in its §6 (the recorded order 2/3/4/25 is unchanged, only the batch size: 212 source files is 2.6× the PM-AUD-02 pair). First-hand counts on the grep basis: Catalog 115 src / 4 migrations / 24 commands / 9 repos / 44 routes / 187 test methods; Search 17 / 0 / 0 / 1 / 3 / 73; Engagement 57 / 3 / 10 / 3 / 22 / 91; Analytics 23 / 1 / 1 / 0 / 3 / 53. The mysql suite covers NONE of the four. Candidate finding classes are hypotheses in the plan (CAT-A..F, SRC-A..G) — none is a finding until read. Execute on the next "lanjut"; it is docs-only (the local-first mandate binds its PM3-REM-01 follow-up).

## Session 2026-12-28 (PM-AUD-03): Catalog + Search — the first finding PROVEN by executing the real engine

- **The work order:** "lanjut" — the prepared plan executed (the recorded rows 2/3; PM-AUD-04 = Engagement + Analytics next). Read-only; zero code paths. Four parallel read-only sub-agent passes (write surfaces · read side + routes + frozen seams · Search · test matrices) whose every cited claim was RE-READ line-by-line before it entered the deliverable — the discipline paid: one headline sub-agent claim (a cache-key collision via `_`→`-`) was REJECTED by reading `CacheAside::entryKey` (the sanitizer `[^a-zA-Z0-9.\-_]` keeps underscores; the `alpha_dash` slug alphabet is a subset of the allowed class).
- **THE FINDING (PM3-SRC-01, P1):** the storefront search is non-functional on MySQL — `MySqlFulltextSearchAdapter::familyIdentityExpression` :177-184 emits `font_families.family_name`/`.foundry` while `PublishedProductProjection::applyBaseJoins` :124 aliases the table `ff` → MySQL 1054 on every term-carrying query → the controller's `catch (Throwable)` renders "Search is temporarily unavailable" as HTTP 200. **Proven, not inferred:** the user-space MySQL made the reproduction a 30-second probe (`Boot::bootConsole` + `Services::searchAdapter()->search(SearchCriteria::fromQuery(['q' => 'serif']))` → `Unknown column 'font_families.family_name'`; no-term listing + suggest fine). The PM2-LIC-04 lesson is now a RULE: **the real engine is an audit instrument — every platform-divergent branch (MySQL-only SQL, FULLTEXT, raw DDL) gets EXECUTED against the local MySQL during an audit, never only read.**
- **Why every lane missed it (the class, named):** a platform-divergent SQL branch proven only by argument recording — `FakeBuilder` records `orWhere` calls, `TermMatchingCompositionTest` :90-99 asserts the COUNT and the tag EXISTS alone, the family fragment's content is never inspected; the SQLite lane takes the correctly-aliased LIKE fallback; the deferral is written down in `SearchResultsPageTest` :15-17 ("the FULLTEXT branch needs MySQL at the owner gate"). Generalization: fakes hide projection defects (PM2-LIC-04); recording builders hide SQL defects; only the real engine executes the branch production runs.
- **Catalog's shape (PM3-CAT-01/02, both P3):** zero conditional CAS in the whole module — the 12-edge status machine is guard-then-unconditional (`ProductRepository::update` by PK, full row, verdict discarded; the guard on the stale read BEFORE `transBegin`), with `product_versions UNIQUE(product_id, version)` as an ACCIDENTAL optimistic lock that fails raw (the racing loser's UPDATE lands, its versions INSERT dies 1062, rollback — never corruption, never a typed verdict; a raced approve × reject leaves the second moderator with a 500 and no explanation). Check-then-insert around five UNIQUE anchors with zero `UniqueKeyViolation` references; `ProductSlugTaken` and `ProductNotEditable` have no test at all. The PM1-CHK-01 / PM1-ORD-01 patterns transfer directly — `products.version` already exists for the conditional contract.
- **Verified-first-hand positives worth reusing as evidence:** permission → ownership → editability → transaction on every creator write; published-only on every public read of both modules; the cache-aside invalidation map is COMPLETE for visibility transitions (3 namespaces version-bumped after commit; `CacheAsideInvalidationTest` enables the cache explicitly because it is OFF under `ENVIRONMENT=testing`); the frozen seams are typed and cast-safe (no PM2-LIC-04-class union on any seam); the MATCH list ≡ the FULLTEXT index; term handling fully parameterized.
- **Shared-kernel note (PM3-SHARED-01, P4):** `PageRequest::offset()` returns float → `TypeError` on a 20-digit `page` (`(int)` saturates to `PHP_INT_MAX`; `is_natural` passes) — 18 callers platform-wide; the clamp belongs in the kernel. Found while auditing Search; it is not Search's.
- **Owner-register notes (PM3-SRC-03) — recorded, not changed:** the unsalted `term_hash` + `actor_id` is a brute-forceable per-user search log held 365 days; no rate limit on `/search` while the specimen beacon carries 30,60; currency-blind price sort with a 2-decimal `price_display`; inactive taxonomy still matches; `SearchIndexingPort` exists in docs only.
- **Sub-agent discipline that worked:** four read-only Explore passes with precise file:line questions cut a 132-file read to ~5 minutes each; the rule is "the sub-agent proposes, the auditor disposes" — every citation re-read, every headline claim reproduced where an engine can reproduce it.
- **Standing HOLD (unchanged):** HARN-09 runtime OPEN/owner-blocked; the owner decision register (DEC-008..014, DEC-018/019, + the three PM3-SRC-03 notes) still gates the owner halves; PV-01..11 owner-controlled. Next per the recorded sequencing: **PM3-REM-01 first (the P1 is live) — RED observed LOCALLY first: the reproduction above IS the RED for the search lane; the moderation race lane REDs on the user-space MySQL** → then PM-AUD-04 (Engagement + Analytics; pre-inventoried in the plan §6) → 1/7/11/23/27 → 15/16 LAST. The batch push's own lanes follow the standing next-session recovery pattern.
- **Next task PREPARED (not executed), on the user's "sambil menunggu ci prepare task selanjutnya":** `docs/plans/2026-12-28-per-module-audit-04-engagement-analytics.md` — PM-AUD-04 = Engagement (57 files: reviews/wishlist/reports, 3 migrations, UNIQUE(buyer_id, product_id) on reviews, UNIQUE(wishlist_id, product_id), UNIQUE(review_id, reporter_id)) + Analytics (23 files: the outbox wildcard recorder, 1 migration, analytics_events with NO UNIQUE and NO FK). First-hand counts on the grep basis: Engagement 91 / Analytics 53 test methods; the mysql suite (17 files now) covers none of the pair. Hypotheses ENG-A..E / ANA-A..E in the plan (the verified-purchase gate through the License seam; moderation transition write shapes; the recorder's `$payload + [...]` union with LEFT keys winning — `DomainEventRecorder::withEventMeta` :93-96 — the PM2-LIC-04 class verbatim; the 14-event taxonomy coverage map; dedup under outbox redelivery; the aggregate SQL executed on the local MySQL). Runs on the next "lanjut" after PM3-REM-01 closes.

## Session 2026-12-28 (PM3-REM-01): the discovery-lane remediation CLOSED — the local RED-first mandate's first full cycle

- **The work order:** "lanjut" ×3 — the PM-AUD-03 remediation executed end to end: RED `2f6ac42` → GREEN `bcae496` → the closure push. **Every RED and every GREEN was OBSERVED LOCALLY FIRST** (the mandate below, held for the first time through a whole batch): RED on this box per lane — the 1054 `Unknown column 'font_families.family_name'` on the real MySQL, `UNIQUE constraint failed: db_product_versions…`, `Undefined constant PageRequest::MAX_PAGE`, five anchors dying raw, `200 is identical to 503`, both race writers reporting success — then CI 52370286676 RED at `Run tests`; GREEN on the full three suites on this box — **Tests 2186/9813 + 50 env-skips · Security 261/837 · MysqlConcurrency 50/2555 on MySQL 8.4.10** — then CI 52373078245 SUCCESS + Schema Contract Matrix 52373073491 (3/3) + Docs Audit Sync 52373313791. Zero migration paths (diff `aa104a1..bcae496`: 12 implementation + 15 test files).
- **What changed (the fixes, by finding):** PM3-SRC-01 — the FULLTEXT family fragment rides the projection's `ff.` alias + `SearchTermMatchingMySqlTest` (the mysql suite's first NON-race lane: an env-gated execution of platform-divergent SQL against the migrated schema — now a STANDING INSTRUMENT for this class) + the fragment-CONTENT assertion; PM3-SRC-02 — HTTP 503 on the controller's infrastructure-failure branch; PM3-CAT-01 — `ProductRepositoryInterface::update(Product, int $expectedVersion): bool` (`WHERE version = <the READ version>` + affected-rows verdict) + `InvalidProductState::concurrentlyModified` + a SQLite lane + `CatalogModerationRaceTest`; PM3-CAT-02 — the two-shape duplicate translation owned by the REPOSITORIES (where the anchors live: `ProductRepository::insert`, `CollectionRepository::insert`/`attachProduct`, `TaxonomyRepository::insert`, `FontMetadataRepository::upsert` convergence, `InvalidLicenseOption::duplicateTemplate` at the input floor) + `CatalogDuplicateTranslationTest` + `CatalogProductCreateRaceTest` (the SILENT arm on the real engine); PM3-COV-01 — `CatalogQueryPinsTest` (the two real query implementations pinned; the creator/admin HTTP-mapping lanes CARRIED FORWARD — they need a Shield session fixture); PM3-SHARED-01 — `PageRequest::MAX_PAGE = 1_000_000`.
- **Lesson 1 — a race lane without a read-hold is not a race lane:** the first draft of BOTH Catalog race lanes passed before any fix, because two child processes merely ran back-to-back and exercised the SEQUENTIAL path. The deterministic window is `HoldingProductRepository` (the Holding* pattern: each child touches its own marker after the stale read and waits for the peer's marker before writing). Rule: **a race lane that is GREEN before the fix proves nothing — the RED must be observed first (which the local mandate forced, and which is exactly why it exists).**
- **Lesson 2 — the default posture fails WORSE than raw (new finding PM3-CAT-08, P4, OPEN):** CI4 4.7.7's `transBegin()`/`transCommit()` pair with the default `transException=false` makes a failed statement SILENT, and `BaseConnection::transCommit()` (L1059-1073) does NOT check `transStatus` — the partial writes COMMIT. In the moderation race the loser's products UPDATE landed while its versions INSERT died silently: the row and its history disagreed and both moderators saw success. Catalog's 23 write commands carry 0 `transStatus` checks; Engagement's 10 commands carry 10 (`if ($db->transStatus() === false) throw`). The known race paths now throw typed BEFORE commit; the general guard (or `AtomicTransaction`) is the remaining posture fix for the next code-carrying batch. Also carried: the mysql teardown does not clear `analytics_events` (the CartUpsert children's appends survive their lanes).
- **Lesson 3 — test-infrastructure failures are READ, not worked around:** the 503 lane's first draft dropped a real stand-in table (it would have poisoned every later lane); the failure now rides a reflection-swapped throwing `SearchQueryInterface` double in the module's service registry, restored in `finally`. Same class: `SearchServices::searchAdapter()` is "not registered" under phpunit → call `Modules\Search\Infrastructure\DatabaseProvider::searchAdapter()` directly; `licenseOptionQuery` needs `LicenseServices::register()` in the test's setUp; `CatalogTestDatabase::stage` is insufficient for recordChange snapshots → `stageAll`.
- **Local runbook additions (user-space toolchain, this batch):** mysql-concurrency children need `PHPRC=/home/vibe-dev/.local/php84/etc` on the parent (`MysqlLane::childEnv()` passes `HOME`/`PHPRC`/`LD_LIBRARY_PATH` through); never run two phpunit processes on one SQLite file (`rm writable/test-db.sqlite`, run solo); probes boot via `Boot::bootConsole` + `.env` (`/tmp/pm-aud-03-probe.php` shape — tmp, never committed).
- **Next per the recorded sequencing:** **PM-AUD-04 (Engagement + Analytics) — IN PROGRESS on the same "lanjut"**: three parallel read-only passes have reported, every headline claim re-read first-hand (the outbox dispatches then marks processed separately — at-least-once; `recordDomainEvent` never reads `outboxEventId`; PRD v2.2:580 demands `event_id`/`correlation_id` on every event; `subscribeToAll` has 0 test hits; the scrub is key-based `/email|password|token|secret|url/i` with no value inspection; `DownloadCompleted` is appended at GRANT time (`RequestDownload.php:261`); `Analytics\Config\Services::register()` appends the wildcard unconditionally; moderation is guard-then-unconditional; `ReviewPolicy` has 0 call sites; 3 minimum events are EMISSION-UNTESTED), and the aggregate/funnel/prune SQL was EXECUTED on the local MySQL (all five reads + `deleteOlderThan` behave; COUNT returns strings on MySQL). Deliverable `docs/audit/PER-MODULE/PM-AUD-04-ENGAGEMENT-ANALYTICS.md` + master inventory §10.6 + ledger rows are the writes that remain. Then: PM4-REM-01 (if warranted) → rows 1/7/11/23/27 → 15/16 LAST.
