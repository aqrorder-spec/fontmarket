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

## Conventions agreed (see docs/CONVENTIONS.md)

- Namespaces `Modules\<Name>\...`; tables snake_case; FK `<table>_id`; enums string-backed; money int minor units; slugs unique-scoped; migrations `YYYY-MM-DD-HHMMSS_Name.php` with fixed prefixes (PLAN §3).
- Views: app/Views/{storefront,account,creator,admin}; ViewModel-only; no queries/storage/network in views (guardrail tests).
