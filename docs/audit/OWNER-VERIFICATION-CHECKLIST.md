# Owner Verification Checklist (session 15; session-16 reconciliation)

> Final verification packet for the owner, per the owner order
> "Fontmarket — Owner Decisions, Production Integration & Release
> Readiness" (2026-12-22), §10. Every agent-side (GitHub-verifiable)
> box in **Section A** is closed with recorded CI evidence at main
> `359fc72` (green run `50946738866` — the `1173b12` run `50945591405`
> is the recorded failure history; citation corrected session 16).
> Sections B–D are owner-only: the agent does NOT check them on the owner's
> behalf; they exist so the owner can execute and initial each item
> exactly once, with the expected result and the evidence to record.
> Companion documents: `docs/audit/EXTERNAL-INTEGRATION-PLAN.md`
> (exact procedures), `docs/audit/MODULE-RELEASE-GATES.md` (gates),
> `docs/runbooks/WAV-01-HANDOFF.md` (deploy/ops runbook set),
> `docs/audit/SESSION-16-RECONCILIATION.md` (evidence consistency
> audit of this pack).

## Section A — GitHub-Verified (agent evidence, closed)

- [x] All applicable server-side validation implemented — matrix:
  `docs/audit/SERVER-SIDE-VALIDATION-MATRIX.md` (incl. defects V-1..V-4
  found and fixed this session with regression lanes: webhook header
  passthrough, Money precision, currency allowlist)
- [x] Authorization and permission checks verified — Security testsuite
  green in CI (authz/IDOR lanes per module; named suite step)
- [x] All credential-free module flows completed — 17 in-MVP modules
  CI-VERIFIED with the fake/local harness (session-14 matrix, unchanged
  in the session-15 update where superseded)
- [x] All applicable automated tests passing — full suite + Security
  suite + migration gate chain + composer audit record + vite build
  at the baseline commit (see PROGRESS session 15 for the run)
- [x] Database migrations verified — migration gate chain (inventory /
  pre / post / status no-pending) is a CI step; no new migration this
  session (schema untouched by the integration batch)
- [x] Security tests passing — named Security suite (rate limiting,
  CSRF, headers, pagination, webhook signature, IDOR, scanner
  fail-closed)
- [x] Frontend build passing — vite build step (`if: always()` posture
  preserved)
- [x] No unresolved critical CI failures — the Actions board is green
  at the baseline
- [x] No secrets committed — credential register carries NAMES only;
  the tree has no `.env`; CI writes a throwaway test env per run
- [x] Audit documentation updated — this session's doc batch (matrix /
  validation matrix / integration plan / this checklist + ledger,
  roadmap, progress, banner updates)

## Section B — External Integration (owner, sandbox credentials)

- [ ] **B1. PayPal sandbox integration verified** —
  `payment.provider=paypal` + sandbox `payment.paypal.clientId /
  clientSecret / webhookId`; one USD order paid end-to-end through the
  sandbox approve→capture→webhook path. Procedure: EXTERNAL-INTEGRATION-
  PLAN.md §1 (steps 1–5). Expected: order `paid`, verified transaction
  row, `payment_webhook_events` row `signature_valid=1`.
  Evidence to record: sandbox app id, paid order number, webhook reply
  bodies, log excerpt.
- [ ] **B2. PayPal webhook verification tested** — tampered-signature
  drill via the PayPal webhook simulator: expected HTTP 401
  `PAYMENT_WEBHOOK_SIGNATURE_INVALID` + forensics row
  `signature_valid=0`; duplicate delivery expected `200 {duplicate:
  true}` with no second business effect.
- [ ] **B3. AWS S3 integration verified** — `asset.storageAdapter=s3`
  + bucket/region/IAM set; upload drill lands the quarantined object
  under the staging key; wrong-credential drill fails closed; presigned
  download works. Procedure: §2. Evidence: bucket + IAM names, upload/
  download excerpts.
- [ ] **B4. Local antivirus integration verified** — `asset.scanner=
  clamd`; clean upload → passed scan row + ready; EICAR upload →
  rejected + never publishable; daemon stopped → upload stays
  quarantined in `scanning` (never silently passed). Procedure: §3.
  Evidence: `asset_scan_results` rows, freshclam log, drill outcomes.
- [ ] **B5. IDR and USD payment behavior verified** — USD pays through
  PayPal sandbox (B1); IDR order payment initiation refuses
  (fail-closed behavior while DEC-IDR-PAYMENT-ROUTE is open).
  Observable per the session-16 flow audit: with
  `payment.provider=paypal`, confirming an IDR cart PLACES the order
  (stays `pending_payment`, no payment attempt row persisted, retry
  safe via idempotent placement) and the buyer sees the generic flash
  "Confirming your order failed. Please try again."; the accurate
  reason (`UnsupportedCurrency … not supported by payment provider
  "paypal"`, wrapped in `GatewayUnavailable`) lands in
  `writable/logs/` only. Evidence: both order numbers + the IDR
  refusal log line. (The generic flash is the current design — finding
  F-1; buyer-facing wording is tied to the owner's
  DEC-IDR-PAYMENT-ROUTE choice, not pre-decided by code.)
- [ ] **B6. External failure scenarios tested** — S3 wrong credentials
  (fail-closed exception), clamd outage (quarantine posture), PayPal
  transport failure during create (attempt not persisted as paid);
  procedures in §2–§4. Evidence: log excerpts per drill.

## Section C — Owner Infrastructure Verification (staging/production)

- [ ] **C1. Staging environment configured** — PHP 8.4 + MySQL 8.4 +
  web server + PHP-FPM per DEPLOYMENT.md; `.env` production values set
  (`CI_ENVIRONMENT=production`, `database.default.*`, `email.SMTP*`).
- [ ] **C2. Required credentials configured securely** — every name in
  `docs/audit/MODULE-CREDENTIAL-REGISTER.md` set through the
  environment/secret manager, values never in files; PayPal live
  requires the explicit `payment.paypal.apiBaseUrl` change (sandbox is
  the default).
- [ ] **C3. External services reachable** — PayPal endpoints, S3
  endpoint, clamd socket/port; from the staging host with production
  egress rules.
- [ ] **C4. Upload and antivirus pipeline verified on staging** — one
  full creator upload with real S3 + real clamd reaching `ready`, plus
  the EICAR + outage drills (B3/B4 rerun on staging).
- [ ] **C5. Payment end-to-end flow verified on staging** — PayPal
  sandbox round-trip against the staging webhook URL (public HTTPS or
  tunneled), including the webhook id subscription for that host.
- [ ] **C6. Production deployment prerequisites checked** — WAV-01 §1
  list: `composer install --no-dev` gate, `migrate --all` + gate chain
  (expected 31 files / 18 namespaces / 64 tables / 81 FK / 109 unique /
  history==inventory), seeder, `npm ci && npm run build`, post-deploy
  smoke; scheduler cron wired (outbox:process, asset:process-queue,
  cart:cleanup, order:expire, checkout:expire-sessions,
  delivery:expire-grants, payment:reconcile, retention:prune-analytics).

## Section D — Final Owner Sign-off

- [ ] **D1.** Owner has reviewed the evidence — the session-15 doc
  batch + the recorded CI runs for every claimed item.
- [ ] **D2.** Owner has completed the applicable manual tests — every
  box in B/C intended for the current release stage is initialed with
  a date.
- [ ] **D3.** Outstanding risks accepted or resolved — in particular:
  DEC-IDR-PAYMENT-ROUTE (IDR payment acceptance), DEC-008 default
  currency, DEC-010/011/014 commission/payout/KYC, DEC-009 guest
  checkout, DEC-012/013 refund/taxonomy — all still TBD by policy and
  explicitly NOT invented anywhere in the code.
- [ ] **D4.** WAV-01 requirements fulfilled — the canonical checklist
  `docs/runbooks/WAV-01-HANDOFF.md` (load test, backup-restore
  rehearsal, cron observation, posture acknowledgments) fully
  initialed; with the real adapters selected (`asset.storageAdapter=s3`
  + `asset.scanner=clamd`) the `FONTMARKET_ACK_UNSAFE_POSTURE` flag is
  no longer required and must be REMOVED (ADR-0022/0023 posture rule).
- [ ] **D5.** Production readiness explicitly approved — an owner
  statement recorded in `docs/CHECKPOINTS.md` (with date and name);
  only then may any module status move past CI-VERIFIED.

## Boundary rules honored in this packet

- STAGING-VERIFIED / OWNER-VERIFIED / COMPLETE appear NOWHERE in the
  agent-authored matrices until the corresponding evidence above
  exists (the agent cannot produce it from GitHub — and never claims
  it did).
- Mock-labeled adapter tests are never presented as provider
  integration; the integration claims live only in Sections B–D with
  owner initials.
