# FontMarket — Agent Continuation & Production Assurance Pack

**Purpose:** handoff package for the next coding agent. This package is a set of instructions, gates, and audit templates; it does not modify the GitHub repository.

## Verified repository baseline (read again before work)

- Repository: `https://github.com/aqrorder-spec/fontmarket`
- Default branch: `main`
- Repository state inspected: README currently identifies `main @ 49b38ad`, CI run `50822044498`, dated 2026-12-21.
- README reports: PHP 8.4 / CI4 4.7 / MySQL 8.4; CI migration gate; PHPUnit 1,075 tests / 4,563 assertions / 0 errors / 0 failures; Vite build green.
- Architecture: modular monolith, pragmatic DDD + CQRS; controllers → application → domain/infrastructure; explicit routes; auto-routing disabled.
- PRD source of truth: `docs/PRD-v2.2.md`; decisions approved by owner in Decision Log/ADR supersede PRD.
- Traceability: `docs/TRACEABILITY.md`; checkpoint ledger: `docs/CHECKPOINTS.md`; business decisions: `docs/SDD_LEDGER.md`; operational owner packet: `docs/runbooks/WAV-01-HANDOFF.md`.
- Product scope in current README: 16 MVP modules; Promotion coupon core is implemented; Engagement is a post-MVP inert placeholder. Do not re-open old audit claims without fresh source evidence.

**Important:** These values are a snapshot from the audit, not a guarantee that `main` has not advanced. Start every work session by fetching the current branch head, CI status, and the named source-of-truth files.

## Read order (mandatory)

1. `README.md`
2. `docs/PRD-v2.2.md`
3. `docs/ARCHITECTURE.md`
4. `docs/CONVENTIONS.md`
5. `docs/permission-matrix.md`
6. `docs/ADR/` relevant to the task
7. `docs/TRACEABILITY.md`
8. `docs/CHECKPOINTS.md`
9. `docs/SDD_LEDGER.md`
10. `docs/runbooks/WAV-01-HANDOFF.md` and relevant runbook
11. Module routes, controller, application command/query, domain, infrastructure, migration, view, tests.

## First commands

```bash
git status --short --branch
git log -5 --oneline --decorate
git fetch origin
git status -sb
composer validate --strict
composer install --no-interaction --prefer-dist
php spark list
php spark migrations:gate inventory
```

Then use the CI-equivalent disposable MySQL 8.4 path from `.github/workflows/ci.yml`:

```bash
php spark migrations:gate pre
php spark migrate --all
php spark migrations:gate post
php spark migrate:status
vendor/bin/phpunit
npm ci
npm run build
```

Do not run destructive migration gates against a developer's shared database. `migrations:gate pre` requires a clean disposable database. Use a disposable MySQL schema/container.

## Current scope recommendation

1. Reconcile evidence and docs before coding: README/PROGRESS/CHECKPOINTS/WAV-01 must agree on the latest CI SHA, run ID, suite count, migration manifest, and owner-only work.
2. Finish owner-side WAV-01 items: real staging load test, quarterly MySQL backup/restore rehearsal, scheduler installation/observation, production post-gate, final owner sign-off.
3. Security harness: add explicit executable tests/gates for authz, CSRF/webhooks, production posture, upload quarantine, secret/log redaction, headers, rate limits, and IDOR.
4. Storefront flow audit: route → controller → query → view-model → view; pagination, deterministic ordering, filter bounds, cache invalidation, analytics instrumentation and failure isolation.
5. Only then pick new feature work from approved PRD/checkpoint. Engagement remains deferred unless PO changes scope.

## Evidence vocabulary

- `VERIFIED-CI`: named test/gate exists and latest green CI includes it. Does not mean production verified.
- `VERIFIED-LOCAL`: reproducible local evidence exists, not CI.
- `OWNER-VERIFIED`: real staging/production-like infrastructure evidence recorded by owner.
- `MISSING`: required implementation/evidence absent after path search.
- `BLOCKED`: code exists but depends on provider, infrastructure, unresolved decision, or owner action.
- `TBD`: business decision not approved. Never invent it.
- `NOT-IN-SCOPE`: explicitly deferred by authoritative scope.

Every audit row must include source path + symbol/route + test path + command/run + commit SHA + evidence tier + residual risk. Do not infer status from a filename alone.

## Agent completion report

At the end of each task, report:
- Requirement IDs and acceptance criteria.
- Files changed and why.
- Tests added/changed.
- Commands actually run and exact result counts.
- CI run URL + commit SHA (if pushed and observed).
- Migration impact / rollback.
- Security impact / threat model.
- Unresolved decisions and risks.
- Checkpoint/traceability/runbook docs updated.
- Explicitly state anything not run or not verified.

Never claim a push, deployment, external integration, malware scan, payment, email delivery, or production test succeeded unless the corresponding system returned evidence.
