# FontMarket

Multi-vendor digital font marketplace — **modular monolith on CodeIgniter 4** (PHP 8.4, MySQL 8.4, Shield auth, Vite assets, database-driven queue).

> **Status: code + tests authored; test execution deferred to the owner environment (client instruction, 2026-12-18).**
> All checkpoints are `NEEDS_REVIEW` per PRD §27.8 until the suite is run by the owner. Nothing on this page claims passing tests — the suite is authored, not executed (WAV-01).

## Source of truth

- `docs/PRD-v2.1.md` — **authoritative PRD** (v2.0 retained in full + §27 Query/Storage/RBAC guardrails). Bahasa Indonesia.
- `docs/history/PRD-v2.0.md` — PRD v2.0 base document, reference.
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
- CI (`.github/workflows/ci.yml`) mirrors the install → migrate (SQLite test config) → phpunit sequence.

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
