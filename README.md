# FontMarket

Multi-vendor digital font marketplace — **modular monolith on CodeIgniter 4** (PHP 8.4, MySQL 8.4, Shield auth, Vite assets, database-driven queue).

> **Status: code + tests authored; test execution deferred to the owner environment (client instruction, 2026-12-18).**
> All checkpoints are `NEEDS_REVIEW` per PRD §27.8 until the suite is run by the owner.

## Source of truth

- `docs/PRD-v2.1.md` — **authoritative PRD** (v2.0 retained in full + §27 Query/Storage/RBAC guardrails). Bahasa Indonesia.
- `docs/history/PRD-v2.0.md` — PRD v2.0 base document, reference.
- `docs/REA-MAP.md` — reverse-engineered engineering map (requirements, state machines, modules, invariants).
- `docs/SPEC.md`, `docs/PLAN.md`, `docs/SDD_LEDGER.md` — superpowers pipeline artifacts.
- `docs/ARCHITECTURE.md`, `docs/ROADMAP.md`, `docs/CHECKPOINTS.md`, `docs/CONVENTIONS.md`, `docs/permission-matrix.md`, `docs/ADR/`.
- `docs/MEMORY.md`, `docs/PROGRESS.md` — live project memory & push log.

## Quick start (owner environment)

```bash
composer install            # installs CI4 4.7.x, Shield, queue, tasks, settings
cp env.example .env         # fill DB/SMTP credentials (no secrets are committed)
php spark migrate --all    # runs Shield + settings/queue + all module migrations in FK-safe order
php spark db:seed All        # roles/permissions + neutral demo taxonomy
php vendor/bin/phpunit       # runs the authored suite (upgrades checkpoints)
npm install && npm run build # Vite assets to public/build
php spark serve              # dev server
```

GitHub Actions CI (`.github/workflows/ci.yml`) mirrors the install → migrate → phpunit sequence.

## Module map

18 modules per PRD §8.2 under `modules/` (Identity, Creator, Catalog, Asset, Search, Cart, Checkout, Order, Payment, License, Delivery, Finance, Notification, Analytics, Admin, Settings are MVP; Promotion & Engagement are post-MVP placeholders). Layering per PRD §9.2: `Domain / Application / Infrastructure / Presentation / Database / Tests`.

## License

TBD (DEC-001 brand + legal review pending). All rights reserved.
