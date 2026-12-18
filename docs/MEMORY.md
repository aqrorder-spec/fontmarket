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
