# ADR-0027 — Production posture: fake payment fails closed; sandbox routes env-gated

- **Status:** ACCEPTED (2026-12-23, audit `a9d1743c` remediation — PAY-004/PAY-007/CI-GATE-001)
- **Context:** the production-readiness audit confirmed that an empty `payment.provider` resolves to the
  deterministic `fake` adapter in EVERY environment, the fake webhook secret falls back to the
  public `dev-secret`, and `/webhooks/fake/*` sandbox routes are registered without any environment
  check. `ProductionPostureGuard` gated storage/scanner only. CI additionally masked a failing
  `migrations:gate post` through un-piped `tee` steps.

## Decisions

1. **Layered fail-closed payment posture (PAY-004).** Under `CI_ENVIRONMENT=production`:
   - `ProductionPostureGuard::assert()` adds a payment section: a provider resolving to `fake` is a
     **non-acknowledgable** violation — `FONTMARKET_ACK_UNSAFE_POSTURE=1` explicitly does NOT cover it
     (money-critical; owner-gating applies only to final credential injection, never to posture — audit
     principle §1). Boot fails closed at both entry points (web `pre_system` + `spark`).
   - `PaymentRules::provider()` throws a loud `RuntimeException` on an empty/absent provider under
     production instead of silently defaulting to `fake` (the default remains for development/testing).
   - `FakePaymentGateway::secret()` throws when `payment.fakeWebhookSecret` is unset under production
     (defense-in-depth behind the boot guard; `dev-secret` remains a dev/testing convenience only).
2. **Sandbox surface gating (PAY-007).** The `webhooks/fake` route group is registered only when the
   environment is not production (route-collection-time check) — production returns 404 for
   `/webhooks/fake/*`. Development/testing keep the current sessionless CSRF-exempt posture because the
   feature-test lane drives the sandbox trigger as the provider stand-in; the fake posture itself is
   already blocked at boot by (1).
3. **CI release gate integrity (CI-GATE-001).** Every piped `run:` in `.github/workflows/ci.yml` starts
   with `set -o pipefail` so `spark migrations:gate ... | tee` surfaces its real exit code; the gate's
   EXPECTED_TABLES manifest absorbs the four Engagement tables via the schema-contract-matrix patch.
4. **Contract-matrix adoption.** The schema-contract package (29 pinned migration fingerprints,
   57 module-owned tables / 539 columns assertions, MySQL 8.4 + MariaDB 11.4 dual-engine workflow,
   parity comparator) is applied additively. Future schema changes require a deliberate manifest update
   — the gate fails closed on unreviewed migration edits by design.

## Consequences

- Production boots with the fake provider can no longer ship silently; deploying with it requires a code
  change, not an env flag (deliberate: webhook forgery with a known HMAC secret is a direct
  `payment_succeeded` forge path).
- Dev/testing lanes are untouched (fake default + sandbox routes + `dev-secret` remain).
- The added guard section runs before module registration (same phase as the existing storage/scanner
  checks), so no boot-order hazard is introduced.
- Gate failures are now release-blocking; the dual-engine contract workflow adds ~2 jobs per push.

## Compliance

- Audit principle "Zero-Excuse Verification" §1: ketiadaan akun live tidak menunda perbaikan —
  semua verifikasi dijalankan via SQLite lane lokal + Actions MySQL/MariaDB.
- Waves 2-4 dari remediasi audit dicatat di `docs/audit/PRODUCTION-READINESS-REMEDIATION.md`.
