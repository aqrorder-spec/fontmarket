# CHECKPOINTS — Status per PRD §19.1

> Rule: a checkpoint is `DONE` only with passing test evidence. Client waiver WAV-01 (tests authored, not executed) → **all statuses are NEEDS_REVIEW** until the owner runs the suite and upgrades them.
>
> Full authoring complete 2026-12-18 (waves 1–6); owner verification protocol = README Quick Start.

| Checkpoint | Req IDs | Implementation | Migrations/Seeds | Tests authored | Status |
|---|---|---|---|---|---|
| CP-0 Foundation docs | — | docs set complete | — | — | NEEDS_REVIEW |
| CP-1 Platform skeleton | AUTH-003/004 | app skeleton, kernel, config | — | architecture tests authored | NEEDS_REVIEW |
| CP-2 Identity | AUTH-001..006, CRT-004 (isolation part) | Shield glue, profiles, audit writer | user_profiles, audit_logs | unit+feature | NEEDS_REVIEW |
| CP-3 Creator | CRT-001..005 | application/store/payout flows | creator tables | unit+feature | NEEDS_REVIEW |
| CP-4 Catalog | CAT-001..009 | products, families, taxonomy, moderation | catalog tables | unit+feature | NEEDS_REVIEW |
| CP-5 Asset | STR-001..007 | storage adapters, upload lifecycle, scan | asset tables | unit+integration | NEEDS_REVIEW |
| CP-6 Search | SRC-001..005 | DB search + indexing port | — (FULLTEXT index in catalog migration) | unit+integration | NEEDS_REVIEW |
| CP-7 Cart | CHK-001..006 | cart lifecycle + server pricing | carts, cart_items | unit+feature | NEEDS_REVIEW |
| CP-8 Checkout | CHK-002..005, PAY-001 | sessions, idempotency, snapshot order initiation | checkout_sessions | unit+feature | NEEDS_REVIEW |
| CP-9 Order | PAY-001 (snapshot), §6.6 states | orders, items snapshot, histories | orders tables | unit+feature | NEEDS_REVIEW |
| CP-10 Payment | PAY-002..007 | gateway adapters, webhook verify/idempotency | payment tables | unit+integration+feature | NEEDS_REVIEW |
| CP-11 License | LIC-001..006 | templates, snapshots, entitlements | license tables | unit+feature | NEEDS_REVIEW |
| CP-12 Delivery | STR-008/009 | grants, limits, audit, streaming | delivery tables | unit+feature | NEEDS_REVIEW |
| CP-13 Finance | FIN-001..006 | ledger, commission, statements, payouts | finance tables | unit+integration | NEEDS_REVIEW |
| CP-14 Notification | NOT (all) | outbox owner, templates, queue dispatch | notification tables | unit+integration | NEEDS_REVIEW |
| CP-15 Analytics | ANA (all) | events, recorder, admin aggregates | analytics_events | unit | NEEDS_REVIEW |
| CP-16 Admin | ADM/SET | moderation queue, users, orders monitor, audit viewer | — | feature | NEEDS_REVIEW |
| CP-17 Settings | SET | typed settings + audit on change | settings (package) | unit+integration | NEEDS_REVIEW |
| CP-18 Integration | — | route aggregation, seeds, `asset:process-queue` command, checkout order FK migration, analytics read-path wiring, Promotion/Engagement stubs, final docs | RolePermissionSeeder + TaxonomyDemoSeeder | E2E scripts authored | NEEDS_REVIEW |

Evidence fields required for `DONE` (owner): test run output, migration OK log, N+1 regression evidence, EXPLAIN plans for listed critical queries (catalog list, product detail, order list, dashboard aggregates).
