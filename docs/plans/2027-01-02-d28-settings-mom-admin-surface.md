# D28-MOM-SURFACE-01 — the Settings/MOM admin HTTP surface (SPEC / PLAN / SDD)

**Trigger (the owner, 2027-01-02):** "Lanjut d28" — the register's own D28 next_action: "remaining: the MOM HTTP/admin surface". The MOM spine (MOM-00..08) is COMPLETE and CI-green (@ a15a766, 2027-01-01): the configuration publish + versioning, the transition state machine (request → preflight → approve → execute, with BLOCKED/cancel), the capability resolver/enforcement, the cache namespace, the events. What does NOT exist (REA, first-hand, this session): any HTTP read of the mode/transition state beyond the typed-settings form — no admin page shows the CURRENT operating mode, the active config version, or the transition history; no button requests/cancels/approves a transition. The write commands and their permissions exist and are lane-tested (`MARKETPLACE_MODE_REQUEST`/`MARKETPLACE_MODE_APPROVE` are already in Permissions::ALL + the matrix doc: **request → creator, approve → admin+finance**).

**The batch's boundary:** presentation + ONE admin read seam only — zero schema (contract v9 unmoved), no new commands, no new permissions, no mode-policy invented (the operating-mode verdict itself stays owner-side: the SSOT's mode rows).

## 1. SPEC

1. **`OperatingModeAdminQuery`** (modules/Settings/Application/OperatingMode): `overview(marketplaceKey)` — the ACTIVE configuration (mode + version + status + overrides count) via `findActive()`, the OPEN transition (if any) via `findOpenForSetting()`, and `recentTransitions(limit 20)` (new repo method `listRecentForSetting`, id DESC). Scalars only (ViewModel rows).
2. **`AdminOperatingModeController`** (modules/Settings/Presentation/Admin; the SettingsController posture — ADMIN_SETTINGS_MANAGE for the page read, then each ACTION's own command permission): `GET /admin/settings/mode` (the overview), `POST /admin/settings/mode/request` (target + reason — RequestModeTransition: creator-or-up permission, preflight, BLOCKED reported), `POST /admin/settings/mode/{id}/cancel` (CancelModeTransition — the requester's own permission), `POST /admin/settings/mode/{id}/approve` (ApproveModeTransition — marketplace.mode.approve), `POST /admin/settings/mode/{id}/execute` (ExecuteModeTransition — approve permission per the command's own gate). Typed refusals (`InvalidModeTransition`, `ModeTransitionNotFound`, `CapabilityException`) → flash errors, never 500s.
3. **View** `app/Views/admin/settings/mode.php` (the SettingsController view posture): the current mode + version card, the open-transition card (from→to, status, preflight report, impact summary, the cancel/approve/execute buttons gated by status + capability flags from the controller), the recent-transitions table (id, from→to, status, requested_by, timestamps), the request form (target select SINGLE_VENDOR/MULTI_VENDOR ≠ current, reason). esc() everywhere; csrf_field() in every form.
4. **Zero schema**: no migration; the contract v9, gate manifest, MigrationInventoryTest untouched. PK/FK posture: untouched.
5. **Lanes** (feature HTTP, the SettingsAccessTest shape): guest → login; buyer → 403 denied state; manager (mode.request) sees the overview + the request form; the request round-trip lands AWAITING_APPROVAL (+ audit + outbox asserted at row level); a no-op target (same mode) answers the typed flash; a second concurrent request answers the open-transition refusal; approver-only lane (admin) approves → EXECUTING→COMPLETED via execute; cancel by requester; a buyer posting request is 403/flash. The overview renders the CURRENT mode + version from the staged active configuration.

## 2. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | `listRecentForSetting` on the repo contract + DB impl | lint + integration lane green |
| 2 | `OperatingModeAdminQuery` + Services factory | lint |
| 3 | Controller + routes (admin/settings/mode group) + view + the settings nav link | lint |
| 4 | Feature lanes (RED per family, then green) | full local suite: two recorded deltas only |
| 5 | Commit + push (PAT) → CI/Smoke/Sync read step-by-step | riders if any, root-caused |
| 6 | Closure: matrix/register re-cite, inventory §31, PROGRESS/SDD, plan ticked, memory | validators + §10.2 green at the closure |

## 3. SDD ledger

| Decision | Value | Why |
|---|---|---|
| Page gate = ADMIN_SETTINGS_MANAGE; actions gate per command | the SettingsController posture | the page is a settings surface; each action's command already owns its authoritative gate (request/approve split is the maker-checker core) |
| Execute button under the approve permission | the command's own gate | ExecuteModeTransition requires MARKETPLACE_MODE_APPROVE (already shipped); no new policy invented |
| One read seam (no separate history page) | recent 20 inline | the A4 bounded-read posture; a full audit view already exists elsewhere |
| Flash-error typed refusals | the coupon shape | a refused admin action is a domain answer, never a 500 |
| Zero schema | presentation batch | all state already exists (marketplace_mode_transitions table since MOM-02) |

## 4. Acceptance criteria

- [x] RED observed before GREEN: the audit-action-name expectation (settings.marketplace_mode_transition_requested — the lane asserted a guessed name) then green 12/51; the no-op refusal never fires because the form never offers the current mode (Lesson 85) — the domain guard is pinned by the integration lanes.
- [x] Full local suite 2715/11536 with exactly the two recorded instrument deltas + 97 skips; Security 279/914 green.
- [x] Zero schema: contract/gate/inventory pins untouched.
- [x] No mode-policy invented; no owner gate closed (the mode verdict itself stays owner-side).
- [x] CI 53313824876 + Smoke live 53313824947 green at the code head, read step-by-step; the Sync fires the §10.2 tripwire at the code head as designed (the closure re-citation satisfies it).
