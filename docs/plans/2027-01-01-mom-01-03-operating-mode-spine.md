# MOM-01..03 — the marketplace operating-mode spine (SPEC / PLAN / SDD)

**Source:** the user's owner directive (2027-01-01): "phase2 yang tidak memerlukan akun kredensial bisa kamu eksekusi, terutama di settings/*" — recorded verbatim. The credentialless Phase 2 work, priority `modules/Settings/*` = the MOM control plane (inventory §4, `NOT EVIDENCED` MOM-01..08; D28's PARTIAL gap). The owner-supplied SSOT `docs/architecture/MARKETPLACE-OPERATING-MODE-ARCHITECTURE.md` (1,190 lines, versioned) IS the spec — this batch executes its TDD sequence **MOM-01..03** (registry/types, persistence/versioning, resolver+guard core with ONE enforcement exemplar); MOM-04..08 (navigation, transitions, cache/events, full regression) are recorded as the follow-up batches.
**Entry state (first-hand this session):** `main` HEAD `00ef362` (docs); code head `f97dd48` (CI `53038269510` etc. all success). Toolchain live (static PHP 8.4.13 + SQLite via CI4 `SQLite3` driver; two calibrated instrument deltas).

## 0. SPEC (from the SSOT's own mandates)

1. **MOM-01 — registry & domain types (§3/§4/§7.2):** `OperatingMode` enum (SINGLE_VENDOR/MULTI_VENDOR — arbitrary strings forbidden); code-defined `MarketplaceCapabilityRegistry` (key/domain/allowed-modes/defaults/requires/risk/disable-strategy/permissions per entry; DB records may only override, never define); `CapabilityDecision` structured object with the stable reasons; dependency-graph validation (unknown `requires`, mode-forbidden dependencies, cycles). Registry keys inventory the ACTUAL module surfaces (the SSOT's rule: "inventory actual modules/use cases before finalizing keys" — 7 keys mapped to real Creator/Catalog/Finance surfaces; no keys for surfaces that do not exist).
2. **MOM-02 — persistence & versioning (§6):** the three core tables + the transitions table (schema now, commands in the MOM-05/06 batches) — `marketplace_settings` (one active configuration per scope; deterministic non-null scope key per the §6.2 engine-parity note), `marketplace_setting_versions` (immutable published snapshots, UNIQUE(setting,version)), `marketplace_capability_overrides` (UNIQUE(setting,capability)), `marketplace_mode_transitions` (UNIQUE idempotency key, FK'd; the state machine's durable record). BIGINT UNSIGNED PKs, RESTRICT FKs to the settings row, UTC DATETIMEs, additive-only. **The initial configuration is seeded IN the migration** (v1, MULTI_VENDOR) — see the SDD's interim-posture decision.
3. **MOM-03 core — resolver/guard/publisher (§4.2/§4.3/§7):** resolution precedence (registry identity → active config → policy validation → authorization), structured decisions, unknown keys fail-closed; the publisher use case (validate draft vs registry, CAS expected-version, immutable version + active-pointer swap atomically, audit + outbox event). ONE enforcement exemplar wired into a real use case (the SSOT's own §7.3 example): `Creator\DecideApplication` guarded by `seller_onboarding`. Full HTTP/worker/CLI integration is MOM-04+.

### Non-goals (recorded, not silently dropped)

- MOM-04..08 (navigation projection, single→multi/multi→single transition commands, cache/events propagation, full regression) — their own batches; the transitions TABLE exists now, its commands do not.
- No `seller_id` columns anywhere (SSOT §6.1/§11); no menu-visibility enforcement; no mode flip by direct update.
- The owner policy decisions stay OPEN (initial mode, capability defaults, maker-checker roles, multi→single disposition — the packet/register rows unchanged).

## 1. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Common kernel: OperatingMode, CapabilityDecision, capability exception (stable codes §7.5), contracts (Resolver/Guard/Provider/Publisher — the ADR-0012 audit/outbox pattern: contract in kernel, implementation in Settings) | unit lanes |
| 2 | Settings domain: capability value object + registry (7 real keys) + dependency validation + REGISTRY_VERSION | unit lanes (U-01..U-07 style) |
| 3 | Migration (4 tables + initial v1 seed) + repository + resolver/guard/provider + publisher use case + Services wiring | integration lanes on the real SQLite schema |
| 4 | Creator `DecideApplication` guard seam + ctor updates at call sites | enforcement lanes (blocked/allowed) |
| 5 | Contract/gate/inventory-test updates (43→44 files, 75→79 tables, +4 uniques, +3 FKs; PK/FK audit note per the standing mandate) | `--check-only` + fixtures + full suite |
| 6 | Full local suite (the calibrated two deltas only) + push + CI/matrix/sync verified first-hand | every step green |
| 7 | Docs: inventory §19, SDD ledger row, register D28 note, PROGRESS, MEMORY lessons; agent memory | validators green |

## 2. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| Contracts in `Common\`, implementation in Settings | the audit/outbox kernel pattern (ADR-0011/0012) | Creator (the exemplar consumer) must not depend on Settings module internals |
| Initial seeded config = MULTI_VENDOR, registry defaults, v1 | **the interim posture mirrors the platform's ENFORCED reality today** (creators own products; moderation/finance/payouts all live) — the owner's initial-mode decision stays OPEN; flipping to SINGLE_VENDOR is a MOM-05/06 transition with the owner approval chain | fail-safe: zero behavior change; a SINGLE_VENDOR seed would BLOCK live creator flows (a regression), no seed would fail-close everything |
| Actor columns (`created_by`/`approved_by`/`updated_by`) = INT NULL, no FK | the migration seeds v1 BEFORE any user exists — an FK to `users` cannot hold; follows the `audit_logs.actor_id` FK-less actor posture | the SSOT §6.1 "adapt ID types/FK conventions to the actual repository" |
| 3 FKs, all RESTRICT, to `marketplace_settings.id` | versions/overrides/transitions belong to exactly one settings scope | the repo's no-CASCADE posture |
| `marketplace_key` = 'fontmarket', scope deterministic non-null | the §6.2 nullable-scope engine-parity warning | MySQL/MariaDB NULL-in-unique divergence |
| Enforcement exemplar = DecideApplication + `seller_onboarding` | the SSOT's own §7.3 example | real surface, real lane |
| Registry keys limited to existing surfaces (7) | the SSOT's "inventory actual modules" rule | no invented keys for absent surfaces |

## 3. Acceptance criteria

- [ ] MOM-01..03 lanes green (registry/decision/dependency fail-closed; resolver precedence; publisher CAS/immutability; the enforcement exemplar blocked when the capability is override-disabled, unchanged when default-enabled).
- [ ] Zero behavior change under the interim config (full suite: only the two calibrated instrument deltas).
- [ ] Schema paths: ONE migration, additive-only, 4 tables; contract/gate/inventory updated deliberately; PK/FK audit note recorded.
- [ ] CI + Schema Contract Matrix + Docs Audit Sync green at the batch head, read first-hand.
- [ ] MOM-04..08 recorded as next batches; no owner decision closed (the packet rows untouched).
