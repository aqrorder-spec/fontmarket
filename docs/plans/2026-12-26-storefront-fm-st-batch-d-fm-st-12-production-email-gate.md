# STOREFRONT Batch D remainder — FM-ST-12 production email boot/configuration guard

Superpowers remediation plan (spec → TDD → implementation → CI-feedback →
closure ledger). Batch context: storefront re-audit
`docs/audit/STOREFRONT/FONTMARKET-STOREFRONT-REAUDIT-2026-12-26-v1.md`
finding FM-ST-12, the ONLY remaining §9 minimum blocker after Batch C
(`0b772f7`). Baseline `0b772f7` / CI runs 51948355660 + 51948355617 GREEN
(Tests 1875/8526 + 36 env-gated skips; MysqlConcurrency 36/2273 zero skips;
migrations:gate PASSED; composer audit 0).

## 1. The finding (re-verified first-hand at baseline 0b772f7)

FM-ST-12 (P1 release gate / operational):

- `app/Config/Email.php` ships `$fromEmail = 'no-reply@fontmarket.invalid'`
  (RFC 2606 reserved placeholder) and `$protocol = 'smtp'` with
  `$SMTPHost/$SMTPUser/$SMTPPass` all empty.
- `env.example` mirrors exactly: `email.fromEmail = 'no-reply@fontmarket.invalid'`
  and `email.SMTPHost / SMTPUser / SMTPPass` blank.
- Re-audit acceptance (agent-side scope): "Add a production boot/configuration
  guard against `.invalid` sender and missing SMTP settings." The deliverability
  half (SPF/DKIM/DMARC, envelope alignment, bounce handling, provider rate
  limits, real delivery across the five template families) is OWNER-SIDE
  evidence and stays out of this batch by design.

## 2. Spec invariant

Under `CI_ENVIRONMENT=production` the application refuses to boot (web
`pre_system` AND the repo `spark` CLI entry — both entry points, the ERN-6
wiring precedent) when the EFFECTIVE transactional email posture is:

1. **Placeholder sender identity** — the resolved `email.fromEmail` host part
   ends with the RFC 2606 reserved `.invalid` TLD (case-insensitive), OR is
   empty;
2. **Incomplete SMTP transport** — the resolved `email.protocol` is `smtp`
   (the shipped default) while any of `email.SMTPHost`, `email.SMTPUser`,
   `email.SMTPPass` is blank.

Every non-production environment (development/testing/staging/harness) passes
untouched — the guard gates production ONLY, so CI (development), phpunit
(testing) and the local harness drills are unaffected.

The gate is **fail-closed with an explicit owner deferral**: the violation set
throws `RuntimeException` (boot aborts) unless the owner sets the dedicated
`FONTMARKET_ACK_EMAIL_POSTURE=1` acknowledgment, in which case boot proceeds
and the deferral is logged LOUDLY (never silent) with the violations returned
to the caller — the ERN-6 `ProductionPostureGuard` semantics, reproduced with
a DEDICATED env so an owner who acknowledged the S3/AV storage deferral
(`FONTMARKET_ACK_UNSAFE_POSTURE`) has NOT thereby silently accepted a broken
email posture: the two deferrals are independent owner decisions.

Boundary decision (documented, consistent with the shipped config):
`email.protocol = smtp` requires host AND user AND pass non-empty — the file
default `SMTPAuthMethod = 'login'` documents the authenticated-relay baseline;
an unauthenticated-relay deployment is a contract change the owner can raise,
not a default this guard blesses. When `email.protocol` resolves to anything
other than `smtp` (e.g. `sendmail`), the SMTP fields are irrelevant and only
the sender-identity check applies.

## 3. Design

### 3.1 `Common\Boot\ProductionEmailConfigurationGuard` (new, final)

Same public shape as `ProductionPostureGuard`:

- `assert(?string $environment = null): array` — non-production early-returns
  `[]`; production evaluates the two checks; empty violations → `[]`; non-empty
  + ACK → log loudly (`log_message` when defined, else `error_log`) and return
  the list; non-empty without ACK → `RuntimeException` naming the gate, the
  violations, and the ACK env.
- Default environment resolution delegated to `PaymentRules::bootEnvironment()`
  (the shared raw mirror of CI4 `Boot\defineEnvironment()` precedence) — null
  argument at the spark entry, explicit `ENVIRONMENT` at the web entry.

**Raw resolution ONLY** (`$_ENV[$key] ?? $_SERVER[$key] ?? getenv($key)`,
never the CI4 `env()` helper — the spark path runs the guard BEFORE
`system/Common.php` loads): the guard must work at BOTH boot phases. This
mirrors `Modules\Asset\Config\AdapterSelection::raw()` — which exists for
exactly this reason. Instantiating `Config\Email` (BaseConfig) is NOT an
option on the spark path: `registerProperties()` needs `service('locator')`
(registrar discovery is ENABLED in `app/Config/Modules.php`), which does not
exist pre-`bootSpark`.

Absent-key semantics distinguish ABSENT (fall back to the shipped file
default) from PRESENT-BUT-BLANK (an explicit empty override stays empty —
`env.example`'s `email.SMTPHost =` line IS an explicit blank). Values are
trimmed of whitespace and surrounding single/double quotes, mirroring CI4's
own `BaseConfig::initEnvValue` unquoting.

### 3.2 Shipped-default mirrors, regression-locked

The guard carries the shipped `app/Config/Email.php` defaults as constants
(`DEFAULT_FROM_EMAIL = 'no-reply@fontmarket.invalid'`, `DEFAULT_PROTOCOL =
'smtp'`, `DEFAULT_SMTP_HOST/USER/PASS = ''`) used as fallbacks for absent env
keys. A dedicated regression lane instantiates the REAL `Config\Email` inside
the booted test framework and asserts every mirror equals the live class
default — drift between the guard's mirrors and the config file becomes a
test failure, so the coupling can never rot silently.

### 3.3 Wiring (both entry points)

- `app/Config/Events.php` `pre_system`, immediately after the ERN-6 posture
  guard: `(new \Common\Boot\ProductionEmailConfigurationGuard())->assert(ENVIRONMENT);`
- repo `spark` entry, immediately after the ERN-6 guard call:
  `(new Common\Boot\ProductionEmailConfigurationGuard())->assert();`

Violation text names FIELD NAMES ONLY (`email.SMTPHost is blank`) — secret
values (SMTPUser/SMTPPass) are never echoed into messages or logs.

### 3.4 Secret handling

No secrets move: the guard reads env values in-process and renders only
field-name-level violation text. No value of any credential appears in
messages, logs, or the ledger.

## 4. TDD lanes (`tests/unit/Common/ProductionEmailConfigurationGuardTest.php`)

Following the `ProductionPostureGuardTest` conventions (explicit environment
argument; raw `$_ENV`/`$_SERVER`/`putenv` staged in try/finally with full
cleanup; `Tests\Support\TestCase`):

1. non-production (development/testing/staging) passes without inspection,
   placeholder sender + blank SMTP in place;
2. production + shipped defaults fails closed — message contains the gate
   identifier, the `.invalid` placeholder violation, the blank-SMTP
   violation, and the ACK env name;
3. production + placeholder only (SMTP complete) fails closed;
4. production + real sender + blank SMTP fails closed naming each blank
   field;
5. production + real sender + complete SMTP passes clean;
6. production + `email.protocol=sendmail` + blank SMTP passes (SMTP fields
   irrelevant), placeholder still caught under sendmail;
7. host match is suffix-and-case-exact: `no-reply@FONTMARKET.INVALID` caught,
   `user@invalid.com` NOT caught (host ends `.com`), bare `user@invalid`
   caught;
8. empty `email.fromEmail` override fails closed (no sender identity);
9. quoted env values are unquoted (`'real@sender.example'` passes);
10. ACK semantics: `1/true/yes/on` acknowledged→violations returned (loud),
    `0/false/off/''/maybe` unacknowledged→throw;
11. shipped-default mirrors equal the live `Config\Email` defaults (drift
    lock — the lane that keeps §3.2 honest);
12. env override wins over file default (real sender via env passes with
    SMTP complete).

## 5. Docs shipped with the fix

- `env.example` Email block: annotate the production gate + the five real
  keys (`email.fromEmail/SMTPHost/SMTPPort/SMTPUser/SMTPPass`) + the ACK env.
- `docs/runbooks/DEPLOYMENT.md`: new "production email posture acknowledgment
  (FM-ST-12)" step beside the ERN-6 step — real sender + SMTP required before
  production, `FONTMARKET_ACK_EMAIL_POSTURE=1` as the loud interim deferral,
  remove the day real SMTP lands.
- Closure ledger (separate commit, per batch convention): STOREFRONT-AUDIT.md
  Batch D disposition + gate status + PROGRESS/MEMORY/SDD_LEDGER rows.

## 6. Boundaries

- OWNER-SIDE (unchanged, restated): real sender domain, SPF/DKIM/DMARC,
  envelope/from alignment, bounce handling, provider rate limits, delivery
  proof for the five template families, SMTP credentials as secrets.
- FM-ST-13 (Batch E: engagement status ledger/matrix reconciliation) is the
  NEXT batch, not this one. FM-ST-05/06/08/14 owner items untouched.
- No migration/schema change: PK/FK audit N/A — no `*/Database/Migrations/**`
  path is touched; the migrations:gate manifest must be unchanged.
- The storefront checkpoint REMAINS **HOLD** after this batch: the §9 minimum
  blocker set is retired agent-side, but the FM-ST-12 release gate closes
  only on the owner-side deliverability evidence; plus the standing owner-side
  gates (quay.io/harness evidence pack, FIN-CP02 owner items).

## 7. Risks

- CI suite impact: none expected — CI_ENVIRONMENT=development (web+CLI) and
  phpunit `testing` both take the early return; the wiring lands in the same
  pre_system pass the ERN-6 guard already occupies.
- PHP runtime is unavailable locally: GitHub Actions CI is the only batch
  executor (the standing constraint); assertions target INVARIANTS (guard
  verdicts), never timing-dependent phenomena — the F01 lesson.
- Test pollution risk (raw superglobals mutated by lanes): every lane stages
  env via try/finally with `putenv` + `$_ENV`/`$_SERVER` unset, the
  ProductionPostureGuardTest cleanup convention.
