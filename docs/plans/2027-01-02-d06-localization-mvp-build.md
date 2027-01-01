# D06-BUILD-01 — the Localization / Multi-Currency MVP root (WO §5; SPEC / PLAN / SDD)

**Trigger (first-hand this session):** SCOPE-D06 RATIFIED-BY-DIALOG 2027-01-02 (**MVP_REQUIRED** — the owner's dialog answer), the five D06/D17 policy rows RATIFIED-BY-DELEGATION earlier the same day (DEC-020/022/023 + 026/027), and **DEC-008's default-currency half decided by the owner's accompanying directive** (ADR-0043, ledger-recorded): *"default currency saat ini fokus ke USD, IDR akan di bangun saat semua sudah tahap produksi"* — default currency = **USD now; IDR activation deferred to the production horizon**. DEC-IDR-PAYMENT-ROUTE stays OPEN, dormant with the deferral.

**Entry state:** remote `main` @ `95e2372` (DEC-RAT-01a); the five policy rows + DEC-026's bounded amendment are RATIFIED; the register's D06 = `MVP_REQUIRED`/`CROSS_CUTTING_ONLY`; contract v7 (45 migrations / 79 tables / 68 module tables / 675 columns / 101 FK / 68 unique assertions); CI 53183586869 + Sync 53183614061 green.

## 1. SPEC — what the MVP root IS (bounded by the ratified policies, nothing invented)

**In scope (LOC-001 + DEC-022/023):**

1. **Module root `modules/Localization`** (Application/Commands + Queries, Config/Services, Database/Migrations, Domain, Infrastructure/Repositories) — the register's 19th standalone root; registered in `app/Config/Modules.php` + `registerModules()`.
2. **`fx_rate_snapshots` (LOC-001; DEC-022):** append-only, operator-entered immutable snapshots — `id` BIGINT UNSIGNED AI PK · `source` VARCHAR(64) (e.g. `admin-bi-midrate` — the documented-reference label, DEC-022) · `base_currency`/`quote_currency` CHAR(3) (in `SupportedCurrencies` — IDR/USD per ADR-0024) · `rate` DECIMAL(24,10) UNSIGNED (exact decimal, never float — PRD §6.9) · `valid_from`/`valid_until` DATETIME (the operator-entered effective window; `valid_until` NULL = until superseded) · `recorded_by` INT FK → `users.id` (RESTRICT; the Standing PK/FK posture) · `created_at`. **UNIQUE(source, base_currency, quote_currency, valid_from)**. No UPDATE path exists anywhere (append-only discipline); CI4 both shapes of the UNIQUE collision classify to a typed `DuplicateFxRateSnapshot`.
3. **`RecordFxRateSnapshot` command (the operator surface, DEC-022):** `spark localization:record-rate --source= --base= --quote= --rate= --from= --until= --by=<operatorUserId>` — actor resolved from the REAL RBAC directory (`ActorContextFactory::forUserId`, fail-closed), gated on a NEW `LOCALIZATION_FX_RATES_MANAGE` permission; validates currencies against the closed set, base ≠ quote, rate > 0 ≤ 10 fraction digits, window shape; appends the row + the audit row (`localization.fx_rate_recorded`) + the `localization.fx_rate_snapshot_recorded` outbox event **inside one `AtomicTransaction`** (invariant 15; the SuspendProduct recipe). Source label pinned to the DEC-022 reference (Bank Indonesia mid-rate, operator-entered — NO external rate API, zero credentials).
4. **`ResolveFxRate` query (the consumer seam):** freshest snapshot for (base, quote) with `valid_from <= now` and (`valid_until` NULL or `> now`); typed fail-closed refusals — `UnsupportedFxPair` (outside the ADR-0024 set), `MissingFxRate`, `StaleFxRate` — **never a silent fallback** (DEC-022's fail-closed rule; WO §5.1 "no silent fallback for money").
5. **The locale half (DEC-023):** `SupportedLocales::ALL = ['id','en']` + `LocaleNegotiator` (Accept-Language q-weighted parse → best of the set, deterministic fallback `en`) + `LocaleFormatter` (intl-based per-locale currency/number/date formatting) — the domain's locale API with lanes; the storefront switcher/view integration lands with the first locale-aware surface (staged, §3).
6. **Contract v7→v8 by script** (46 migrations / 80 tables / 69 unique assertions / 102 FK / +1 module table), `MigrationInventoryTest` 45→46, the fixtures pins resynced.

**Out of scope (staged, recorded — the honest deferral boundary):** the checkout rate-lock wiring + the nullable rate-lock columns on `checkout_sessions`/`orders` (WO §5.1 rule 9 — gated on **IDR activation** per DEC-008/ADR-0043: with USD-default and no second active currency there is no conversion at checkout to lock); the `locale_messages` catalog table + its admin surface (ships with the first catalog-consuming surface — no dead schema); the storefront locale switcher; DEC-IDR-PAYMENT-ROUTE (OPEN, dormant); the ten other domains.

## 2. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Phase-1 docs (this commit): scope row + DEC-008/ADR-0043 records + this plan + self-test resync | packet + register validators green locally |
| 2 | The module: migration + Domain (entity/exceptions/policy) + Application (command + query) + repo + Services/Routes wiring + CLI command + permission constant | RED lanes observed against pre-code state (new module → lanes first, code, GREEN) |
| 3 | Lanes: unit (negotiator matrix, formatter id/en, window resolution + the three typed refusals, rate validation), integration (UNIQUE both shapes typed; append-only immutability; outbox row name/payload/status; audit row; actor gate fail-closed), MigrationInventoryTest + contract regen v8 | full local suite: only the recorded instrument deltas |
| 4 | Commit + push (PAT, per batch) | CI + Matrix + Sync read step-by-step, green |
| 5 | Docs closure: register D06 → IMPLEMENTED + module_root; the packet's SCOPE-D06 row exits (the ratification log preserves the record; the packet keeps exactly the register's still-no-root domains — validator contract); inventory block; register/matrix re-citation; MEMORY; PROGRESS | validators + §10.2 green at the evidence commit |

## 3. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| One table, not two | `fx_rate_snapshots` only; `locale_messages` deferred | DEC-023's locale half needs no persistence for negotiation+formatting; a catalog table without consumers is dead schema (the re-audit's own rule) |
| Rate = DECIMAL(24,10) | exact, not float | PRD §6.9 bans FLOAT/DOUBLE; DECIMAL is exact; ≤10 fraction digits validated at the command |
| Operator-entered window (from + until, until nullable) | no invented TTL | DEC-022 "usable only inside its effective window" — the operator owns the window; no policy number invented |
| CLI is the operator surface | `localization:record-rate --by=` | the outbox:replay/payment-CLI precedent (RBAC-resolved actor + audit; no HTTP admin surface needed for an internal rate feed) |
| Rate-lock staged behind IDR activation | no checkout_sessions/orders columns this batch | DEC-008/ADR-0043: USD-default single-active-currency ⇒ no conversion at checkout today; WO §5.1 rule 9 (cross-module columns only after Matrix review) + honest deferral |
| recorded_by FK RESTRICT | the standing PK/FK posture | no ON DELETE CASCADE anywhere; users.id INT match |
| Event name | `localization.fx_rate_snapshot_recorded` | module.entity_action convention (outbox_events.source_module='localization') |
| SCOPE-D06 leaves the packet at closure | log preserves the RATIFIED record | the packet-validator's own contract: scope rows cover exactly the register's no-root domains; the implemented domain exits, the log keeps the decision |

## 4. Acceptance criteria

- [ ] RED observed for every behavioral lane family (window refusals, UNIQUE classification, gate fail-closed) before GREEN.
- [ ] Full local suite: only the recorded instrument deltas; Security suite green with the new gate lane.
- [ ] Contract v8 verified by regen-script + CI Matrix on both engines + parity; `MigrationInventoryTest` green at 46; no PK touched, no FK removed; one table + one FK + one unique added (80/102/69).
- [ ] The rate path is append-only (no UPDATE anywhere); the three typed refusals never fall back silently.
- [ ] No credential, no external rate API, no invented TTL/legal rate, no owner gate closed (SCOPE-D17 stays OPEN; the 21 OPEN policy rows untouched).
- [ ] CI + Docs Audit Sync green at the evidence commit, read step-by-step; the register D06 row carries module_root + IMPLEMENTED + CI_PASS evidence.
