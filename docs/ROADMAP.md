# ROADMAP — Phase Plan (from PRD §19)

| Phase | Scope | Branches | Status |
|---|---|---|---|
| 0 — Product & Architecture Foundation | docs/PRD, REA-MAP, ADR set, permission matrix, conventions, checkpoints | `docs/foundation` | NEEDS_REVIEW (WAV-01) |
| 1 — Core Platform Foundation | CI4 skeleton, PSR-4 modules, routes+filters, Shield, RBAC baseline, migration framework, logging/audit baseline | `feature/platform-skeleton`, `feature/identity` | NEEDS_REVIEW |
| 2 — Creator & Catalog | creator onboarding/store, taxonomy, product/font model, editor+specimen, moderation, public catalog+search, SEO/sitemap | `feature/creator`, `feature/catalog`, `feature/search` | NEEDS_REVIEW |
| 3 — Asset Pipeline & Delivery Foundation | storage adapters, public/private separation, controlled upload, quarantine/scan/checksum/versions, entitlement-aware download | `feature/asset`, `feature/delivery` | NEEDS_REVIEW |
| 4 — Commerce & Payment | cart, checkout, order snapshots, sandbox gateway, webhook idempotency, payment history, entitlement issuance, library | `feature/cart`, `feature/checkout`, `feature/order`, `feature/payment`, `feature/license` | NEEDS_REVIEW |
| 5 — Finance, Creator Dashboard & Admin | commission snapshot, append-only ledger, statements, payouts, admin tools, refund workflow, audit viewer, settings | `feature/finance`, `feature/notification`, `feature/analytics`, `feature/admin`, `feature/settings` | NEEDS_REVIEW |
| 6 — Hardening, Analytics & Growth | performance profiling, Redis cache-aside, search improvements, load tests, runbooks | future session | DEFERRED |

Gate evidence for every phase is pending owner-side test execution (WAV-01). Promotion & Engagement modules are post-MVP placeholders only.
