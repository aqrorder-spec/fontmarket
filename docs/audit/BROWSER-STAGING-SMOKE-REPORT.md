# Browser & Staging Smoke Report (WO Phase 7 §10.3-3)

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main`
**Environment labels are exact (WO §8.5): the interaction smoke ran against the CI-isolated local application (`ci`); the staging smoke is `NOT_RUN`. A CI-hosted smoke is not a staging pass. No VLM pass upgrades any deterministic assertion and no deterministic pass is called a visual pass (§8.1).**

## 1. The interaction smoke — evidence

| Item | Value (verified first-hand through the Actions API this session) |
|---|---|
| Harness | Vercel `agent-browser` 0.45.1 pinned in `package.json` + lockfile; scenarios `tests/browser-agent/scenarios/{guest,buyer,creator,access,responsive}.sh` + `_lib.sh`; runner `scripts/browser-agent/smoke.sh` + `normalize.py`; the app served by one `php -S` behind `scripts/browser-agent/router.php` on the isolated `fontmarket_browser` database, seeded by `SmokeSeedTest.php` through the production journey paths |
| Best runs | Local GREEN twice in a row, SOLO: **64 passed · 0 failed · 8 known-fail · 2 workaround · ~29 s** (guest 12/0/1 · buyer 17/0/3 · creator 16/0/1 · access 11/0/0 · responsive 8/0/3) |
| CI runs (four executions, each read first-hand) | `52833213015` FAILURE at the serve step (cause established by reproduction in a `.env`-free worktree: `ENVIRONMENT=testing` selects CI4's SQLite `tests` group — MEMORY Lesson 42) · `52836115092` FAILURE inside the smoke step after 13 s, non-deterministic, log unreadable, **cause NOT claimed** · `52838478576` @ `7db9dc5` SUCCESS (check run `163567343300`) · `52839621043` @ `da47b6e56d99…` SUCCESS (check run `163570549239`) |
| Final evidence | CI run `52839621043` completed/success; job `PHP 8.4 / agent-browser — five journeys on the isolated app`; the smoke step + the check-run publish step + the evidence upload each success. Check run `163570549239` read without a token: `steps: 64 passed, 0 failed, 8 known-fail (recorded findings), 2 via workaround` — the eight KNOWN-FAIL lanes reproduce findings F-9/F-10/F-11/F-12/F-14/F-20×3 on the CI runner exactly as locally |
| Artifacts | `browser-agent-smoke-evidence` (summary, steps, sanitized screenshots of seeded fictional pages only; `seed.json` — which carries the seeded test password — stays outside the artifact) |
| Journey content | guest storefront (listing/filters/product detail), buyer (login → cart → checkout → fake payment → order → library → authorized download), creator (dashboard → product draft/editor → safe upload path), access control (guest redirected; buyer 403 on admin; foreign order/library/license denied), responsive (1440×900 + 390×844, `scrollWidth <= innerWidth`) |

## 2. VLM visual checkpoints (selective, reported apart — §8.4)

The Phase 5 execution read five PNGs of the green run (product desktop, product mobile, listing mobile, checkout, editor): **3 PASS · 2 FAIL = F-20** (the clipped primary navigation on a 390 px viewport; the same finding pinned by the three responsive KNOWN-FAIL lanes). The structured `vlm-review.json` sits in the run directory under the ignored `artifacts/` (never committed); the recorded result is reproduced here rather than re-claimed. **`VLM_VISUAL_REVIEW` for the current run set: 3 PASS / 2 FAIL (recorded at `da47b6e`); for staging: `NOT_RUN`.** Seeded fictional pages only — no credentials, no personal data, no private masters sent to any VLM service.

## 3. Staging smoke — `NOT_RUN`

No staging environment exists. `staging-agent-browser-smoke.yml` was deliberately **not** created by Phase 5 (WO §8.5: never run against an untrusted URL; `BASE_URL` must come from a protected GitHub Environment the owner provisions). The staging checklist that would apply (health/readiness, catalog/collections/detail render, buyer cart-to-checkout-to-sandbox-payment-to-library, preview/font loading, download authorization, no fatal errors, VLM checkpoints at the defined points) stands ready as §8.5's assertion list and cannot be marked anything but `NOT_RUN` until the owner provisions the environment and test identities. **A localhost or CI-hosted pass is never a staging pass.**

## 4. Recorded findings this evidence carries (NOT decided here)

`F-9` (no checkout-start control in any view — P0-class UI gap), `F-11` (the fake payment sandbox can never find its own session across requests — PHP destroys object state per request; a design choice the owner must make), `F-12` (no download control reaches the delivery routes — P0-class UI gap), `F-10` (no sort control on the catalog listing), `F-14` (creator area reachable by URL only), `F-16` (creator read surfaces render for a non-creator — write lane holds), `F-18` (save-success notice never renders), `F-20` (navigation overflows 390 px). The six production fixes of Phase 5 (F-13, F-15, F-17, F-19, F-21, F-22) and the F-23 test-infrastructure fix are already in the tree and covered by their regression lanes.

## 5. Disposition

- **Interaction smoke (real browser against the isolated CI app): PASS — 64 steps, 0 failed, at `da47b6e` with the check-run evidence; historically green also at `7db9dc5`.** Flow-matrix rows FL-110..114.
- **VLM visual checkpoints: 3 PASS / 2 FAIL as recorded; staging visual review `NOT_RUN`.**
- **Staging smoke: `NOT_RUN` — owner-side environment gate (WO §8.5/§11 order 8).**
