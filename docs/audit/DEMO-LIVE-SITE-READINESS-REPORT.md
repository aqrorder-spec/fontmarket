# Demo & Live-Site Readiness Report (WO Phase 7 §10.3-4)

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main`
**Environment tiers are kept distinct per WO §9.1 — a local rehearsal is never a live site; a preview is not production.**

## 1. Current tier inventory (first-hand)

| Tier | Status | Evidence |
|---|---|---|
| `LOCAL_DEMO` | **available** (developer capability, not a deliverable) | `php spark serve` + the Quick Start in `README.md`; the Phase 5 smoke serves the real app locally through `scripts/browser-agent/router.php` on an isolated database |
| `PREVIEW_DEMO` | none configured (and none required) | no branch/PR preview pipeline exists or is claimed |
| `PUBLIC_DEMO` | **deployed — a static UI showcase, not the application** | https://fontmarket-demo-uv86.zai-ai.site (ZCode Sites, siteId 2138271455562072064): the self-contained `demo/fontmarket-demo.html` (160.5 KB, fictional/demo data only, no backend, no payment capability, no private masters). The demo's sources + build + docs live on branch `demo/live-site` (`docs/demo/DEMO-LIVE-01-*.md`: SPEC/PLAN/SDD-LEDGER/REA-MAP/PKFK-AUDIT-NOTE) — **`main` does not carry the deployment; the merge decision is the owner's** |
| `STAGING` | **not provisioned** | no staging environment, URL, protected GitHub Environment, or test identities exist; the staging browser smoke is `NOT_RUN` (see BROWSER-STAGING-SMOKE-REPORT) |
| `PRODUCTION` | **not configured** | no deploy workflow, no production URL, no DNS/TLS posture; `app/Config/App.php` default base URL remains localhost (insufficient evidence by design — never guessed) |

## 2. Why the public demo is a showcase, not a live site (§9.1/§9.2 discipline)

The deployed page is the single-file static demo of the storefront design language — it exercises no PHP route, no database, no payment provider, no asset storage. It was deployed through ZCode Sites (Node `static-server.mjs`; the `python3 -m http.server` variant fails WARMUP in that runtime) and verified live at deployment time (batch DEMO-LIVE-01, closed agent-side 2026-12-30; its owner-side register stays open — F14/PD-02/03/04 and the remaining demo gaps). **Calling it a live site would violate §14's no-go list; it is recorded at exactly its tier.**

## 3. Deployment workflow discovery (§9.2) — current truth

- The repository's CI does **not** deploy anything (verified: `ci.yml` is a test/build gate only; the runbooks `DEPLOYMENT.md` / `STAGING-ENVIRONMENT.md` / `DEMO-ENVIRONMENT.md` / `PRODUCTION-RELEASE.md` are the documented procedures awaiting an owner-approved platform decision).
- No `deploy-preview.yml` / `deploy-staging.yml` / `staging-browser-smoke.yml` exists, because no hosting provider, target URL, or credential owner has been approved. No target was guessed and no deploy workflow was created speculatively.
- `composer.json` homepage remains a placeholder — a recorded insufficiency, not a defect.

## 4. Public-demo safety posture (§9.3) for the deployed showcase

- Fictional seeded content only; no real creator/buyer data; no real payout/bank information; no live payment/capture/refund capability (no backend at all).
- No admin account exposure; the demo carries no credentials or private masters.
- Rate limiting/abuse controls and cost caps are the platform's (ZCode Sites) at this tier; the application-level controls become relevant only when the real app is demo-deployed.

## 5. The §9.4 live-site verification checklist — production gate

**All sixteen items remain unchecked**: exact production URL in protected release metadata · DNS/TLS/HTTPS/HSTS · `app.baseURL` + canonical URLs · production boot posture · MySQL production schema gates · private S3 posture (BPA/versioning/lifecycle) · real ClamAV drills · real payment provider route/webhook authenticity · real SMTP/SPF/DKIM/DMARC + bounce handling · CDN CORS/cache/browser font delivery · scheduler/outbox/asset/reconciliation jobs observed · backup/restore rehearsal · monitoring/alerting/retention/incident ownership · browser smoke at the release SHA on the deployed environment · ratified business/legal/tax/payout policies · owner sign-off of the release checklist. **A green CI build alone cannot satisfy this checklist (§9.4); nothing here claims otherwise.**

## 6. Disposition

- **Demo/live-site URL status: public demo deployed (static showcase, `demo/live-site` branch, merge decision owner-pending); staging NOT provisioned; production NOT configured.**
- The path to a real live site runs through the owner gates in order: platform/hosting decision → staging environment + protected identities → the §9.4 checklist with owner evidence → release sign-off. Every credentialless engineering half (the application, its tests, the smoke harness) is already in place and evidenced in the other four §10.3 reports.
