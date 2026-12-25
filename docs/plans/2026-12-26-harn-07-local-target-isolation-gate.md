# HARN-07 Remediation Plan — Fail-Closed Local-Target Isolation Gate for `harness:drill`

- **Date:** 2026-12-26 (Asia/Jakarta)
- **Source finding:** [FIN-CP02-HARNESS-REAUDIT-2026-12-26](../audit/HARNESS/FIN-CP02-HARNESS-REAUDIT-2026-12-26.md) — HARN-07 (P1)
- **Baseline:** `c88d53a` / CI [51823116769](https://github.com/aqrorder-spec/fontmarket/actions/runs/51823116769) SUCCESS
- **Pipeline:** superpowers (spec → TDD plan → red/green via CI → closure ledger); audit-first, no source changes without this batch.

## 1. Spec (the safety invariant)

**Invariant HARN-07-ISOLATION:** the harness drills (`spark harness:drill`, both the default smoke run and the `minio` profile) may execute their drill factories ONLY when every configured drill target is the DOCUMENTED local harness target:

| Target | Required effective value (runbook §1/§2, compose) |
|---|---|
| S3 endpoint (`asset.s3.endpoint`) | loopback host (`127.0.0.1` / `localhost` / `::1`) + port `9100`; empty endpoint = the AWS `s3.<region>.amazonaws.com` default = remote = denied |
| S3 bucket (`asset.s3.bucket`) | exactly `fontmarket-harness` (the compose one-shot creator's bucket) |
| S3 addressing (`asset.s3.pathStyle`, `asset.s3.useHttp`) | path-style `true`; plain HTTP `true` (the documented MinIO posture) |
| clamd (`asset.clamd.host`/`port`) | loopback host + TCP `3310` (empty port resolves to the adapter's default 3310; empty host = unix-socket mode = not the documented TCP harness target = denied) |
| SMTP (`email.SMTPHost`/`email.SMTPPort`) | loopback host + port `1025` — an empty port resolves to `Config\Email`'s 587 default (a production relay posture) and is denied; empty host is a SKIP (no mail target, no violation) |
| Environment (`CI_ENVIRONMENT`) | anything except `production`; UNSET boots production per the spark entry's documented precedence and is therefore denied as well |

The gate runs AFTER `postureGate()` (label posture, HARN-03) and BEFORE any drill factory is invoked (`$this->drillFactory ?? defaultDrillFactory()`), for BOTH profiles. A denial is a `TARGET_NOT_ISOLATED` verdict, exit 1, drills never executed, and no remote/production target is ever touched. There is deliberately NO acknowledgment bypass in the drill command: real-provider smoke testing stays a separate, explicitly authorized future surface (per the re-audit's safety contract), not this command.

**Why uniform across profiles:** the re-audit's acceptance spec is "no remote/production target may be touched" by the local harness drills; a default-profile smoke run configured against remote S3/clamd/SMTP performs the same real PUT/GET/DELETE + INSTREAM + SMTP send as the `minio` profile, so target isolation cannot be a `minio`-only control.

## 2. REA (current seams, verified at baseline)

- `HarnessDrillCommand::run()` — `postureGate()` (labels only) → `($this->drillFactory ?? defaultDrillFactory())()` → `drill()`. The control-flow seam before the factory is the HARN-07 gate point.
- `S3SigV4Adapter::fromEnvironment()` — `asset.s3.endpoint` optional; `hostHeader()` falls back to `s3.<region>.amazonaws.com` when empty; `boolish()` accepts `1/true/yes/on`.
- `ClamdAssetScanner::fromEnvironment()` — host wins over socket; empty port with a host set defaults to 3310.
- `app/Config/Email.php` — `$SMTPHost = ''`, `$SMTPPort = 587` (the effective default when `email.SMTPPort` is unset).
- `phpunit.xml` pins `CI_ENVIRONMENT=testing` via `<server>`; `spark` documents the DotEnv→process-env→production precedence.

## 3. Design

Two new pure classes in `app/Common/Harness` (the tested layer; the command stays a thin shell):

1. `HarnessTargetSnapshot` — a readonly VO of the EFFECTIVE target facts (ci environment, storage/scanner selection, SMTP host/port, S3 endpoint/bucket/pathStyle/HTTP, clamd host/port) with `fromEnvironment()` doing the raw reads ONCE (the repo's superglobals-then-process-env precedence; booleans mirror `S3SigV4Adapter::boolish`).
2. `HarnessTargetIsolation::gate(string $profile, HarnessTargetSnapshot $targets): ?HarnessDrillVerdict` — collects EVERY violation (the operator sees the full list, the postureGate convention) and returns a `HarnessDrillVerdict::TARGET_NOT_ISOLATED` denial (exit 1) or `null` (isolated, proceed).

`HarnessDrillVerdict` gains the `TARGET_NOT_ISOLATED` verdict constant and a `denial()` named constructor (the constructor stays private; external gates construct denials through it). `postureGate()`/`resolve()` semantics are UNCHANGED — HARN-03/HARN-06 behavior is frozen.

The command wiring is three lines: snapshot → gate → denial short-circuit before the factory. The usage docblock is corrected to the runbook's exact target contract (the `http://`-prefixed endpoint example was a doc slip; the adapter's `endpointHost` is `host:port`).

## 4. TDD plan (red → green, executed by CI — PHP is unavailable in the sandbox)

**New `tests/unit/Common/Harness/HarnessTargetIsolationTest.php`** (pure gate lanes; defaults = the documented local target set):

- positive: documented local targets pass for `minio` AND the default profile; the default local posture (local storage / noop scanner / empty SMTP) passes; loopback aliases (`localhost`, `[::1]:9100`) pass; an unset clamd port resolves to 3310 and passes; `development`/`testing` environments pass; a scheme-prefixed local endpoint passes (tolerant parse).
- negative (each one `TARGET_NOT_ISOLATED`, exit 1): empty S3 endpoint (AWS default); remote endpoint (`s3.us-east-1.amazonaws.com`, `10.0.0.5:9100`, scheme-prefixed remote); wrong port (`127.0.0.1:9443`); `useHttp` false; `pathStyle` false; wrong bucket; remote clamd host; wrong clamd port; socket-mode clamd (empty host); remote SMTP host; wrong SMTP port; UNSET SMTP port (587 default posture); `CI_ENVIRONMENT=production` (both profiles); UNSET environment (boots production); default-profile remote S3; default-profile remote SMTP; default-profile remote clamd.
- summary honesty: names the offending keys, states the documented targets, states "No drill was executed … (fail-closed)".

**Updated `tests/unit/App/Commands/HarnessDrillCommandTest.php`:**

- setUp forces ALL target keys explicitly (deterministic regardless of runner env; the 4a5b075 snapshot lesson).
- the configured-minio lane's fixture becomes the FULL documented local target set (endpoint/bucket/pathStyle/useHttp/clamd host+port/SMTPPort) — the runbook §2 contract.
- new command-level denial lanes, each asserting exit 1 AND the injected factory was NEVER invoked: remote S3 endpoint under `minio`; `CI_ENVIRONMENT=production` (both profiles); default-profile remote SMTP relay; default-profile remote clamd host.

**Frozen:** `HarnessDrillVerdictTest` (postureGate/resolve lanes), `HarnessDrillTest` (runner), adapter tests — no changes to their subjects.

## 5. Gates

- CI: unit Tests / Security / MysqlConcurrency (zero skips) / migrations inventory-pre-post + `migrate --all` + `migrate:status` / composer audit / frontend build — all green on the batch commit.
- The `harness:drill` CI strings remain command-test output over injected doubles (NOT real service evidence — unchanged owner-side boundary).

## 6. Boundaries (explicitly out of this batch)

- Real docker compose / MinIO / ClamAV / Mailpit execution + the §5 evidence pack → owner-side (re-audit gate item 3).
- Real-provider verification per EXTERNAL-INTEGRATION-PLAN → owner-side (gate item 4).
- MinIO stand-in migration post-EOL decision → owner-side (gate item 5).
- A real-provider smoke command/profile (separate, explicitly authorized) → future batch if the owner requests it.
- Migration PK/FK/property audit: N/A — no migration or schema path changes.
- Frontend-design / VLM / reference-image comparison: N/A — backend/CLI/adapter audit. Scale/measurement: N/A — no performance-path change.
