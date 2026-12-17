# SPEC — FontMarket MVP Engagement

> Superpowers pipeline deliverable (design/spec). Source of truth: `docs/PRD-v2.1.md`.
> Approved decisions from Product Owner (chat session 2026-12-18): scope = entire MVP; branch-per-module + PR push strategy; baseline = PRD-recommended technical defaults; repo docs in English; **code + tests authored, test execution deferred to owner environment**.

## 1. Objective

Implement the full MVP scope of PRD §4.1 as a CodeIgniter 4.7 modular monolith: Identity, Creator, Catalog, Asset, Search, Cart, Checkout, Order, Payment, License, Delivery, Finance, Notification, Analytics, Admin, Settings. Post-MVP modules (Promotion, Engagement) are scaffolded as inert placeholders only.

## 2. Hard constraints

1. **No runtime execution of the test suite in the authoring environment.** Tests are authored alongside code but not executed (client instruction 2026-12-18). Therefore no checkpoint may be marked `DONE`; per PRD §27.8 all touched checkpoints are `NEEDS_REVIEW` until the owner runs the suite (see `docs/CHECKPOINTS.md`).
2. `vendor/` is never committed. Dependencies are declared in `composer.json` / `package.json`; the owner runs `composer install` and `php vendor/bin/phpunit` in their environment.
3. TBD business decisions (DEC-001..020 items) are never invented: values come from config/settings with neutral defaults and are explicitly marked TBD.
4. PRD architecture rules are binding: layer dependency direction (§9.3), module table ownership (§8.2/8.3), controller purity (§0.3, §27), invariants (§7).
5. Every progress increment is pushed to GitHub as branch + PR per module (client instruction).

## 3. Deliverables

- Repo skeleton: composer.json, app/Config, app/Common shared kernel, public/index.php, env.example, phpunit.xml, Vite assets pipeline, GitHub Actions CI.
- 18 module directories; 16 MVP modules fully implemented (Domain/Application/Infrastructure/Presentation/Database/Tests per PRD §9.2); Promotion/Engagement as inert stubs with README.
- Migrations for every MVP table (PRD §10) in merge order; seeds for roles/permissions/taxonomy demo data (non-business).
- Server-rendered views: storefront, buyer account, creator portal, admin (app/Views/** per PRD §27.3).
- PHPUnit tests: unit (domain rules), integration (repos/adapters with fakes), feature (authorization/isolation/idempotency), architecture (boundaries + view purity).
- Docs: REA-MAP, SPEC (this file), PLAN, SDD_LEDGER, ARCHITECTURE, ROADMAP, CHECKPOINTS, MEMORY, PROGRESS, CONVENTIONS, permission-matrix, ADR set.

## 4. Acceptance criteria (per module)

Each module PR must satisfy: requirement IDs covered; layer boundaries respected; state machines validated in domain; authorization at use-case boundary; money as integer minor units; snapshot rules; outbox events for post-commit side effects; tests authored per test-lane mapping in REA-MAP §9; PROGRESS.md updated. Evidence-of-execution items (query counts, EXPLAIN, N+1 runs) are marked pending owner execution.

## 5. Out of scope (this engagement)

Guest checkout (DEC-009 TBD), real provider credentials, license business terms, commission business values, actual E2E runs, Redis adoption (file/database drivers only), Meilisearch/OpenSearch, coupon/review/wishlist features.

## 6. Risks

Top risks: untested code shipped (mitigation: owner runs suite; checkpoints NEEDS_REVIEW; CI workflow provided); vendor API drift vs memorized CI4 4.7/Shield APIs (mitigation: ADR-0014 documents verification step `composer install && php spark list` before first run; the client-uploaded appstarter zip (v4.7.7) is used as an on-disk API reference during authoring); S3 SigV4 hand-rolled signer (mitigation: unit tests + local adapter default). Full register in SDD_LEDGER.

## 7. Open questions for Product Owner (non-blocking, defaults parameterized)

All DEC items already marked OPEN in REA-MAP §7 remain owned by Product Owner/Tech Lead; none were silently decided by the agent (per PRD §0.3).
