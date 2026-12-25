# FontMarket — Reaudit Before Next Checkpoint

- **Audit date:** 2026-12-26 (Asia/Jakarta)
- **Repository:** `aqrorder-spec/fontmarket`
- **Branch:** `main`
- **Reviewed HEAD:** `c88d53a1fa1add916bd80f45d5e0adfdf21da308`
- **Implementation HEAD:** `677c99bac7f1075974a0dfc57eb16fdfe5867bb7`
- **Latest CI:** [51823116769](https://github.com/aqrorder-spec/fontmarket/actions/runs/51823116769) — SUCCESS
- **Mode:** read-only re-audit; no repository changes.
- **Scope:** HARNESS-REM remediation HARN-01..06, harness command and adapter wiring, ClamAV INSTREAM path, Compose/runbook, CI and ledger closure.

## 1. Executive decision

**HARN-01..06 are supported as agent-side code/test remediations by source inspection and four green implementation CI runs. The checkpoint is still NOT READY for real integration acceptance.** The local Compose harness has not been executed with MinIO/ClamAV/Mailpit, and a new safety gap is present:

**HARN-07 — P1: `harness:drill minio` does not constrain the configured endpoints to local harness services.** Its posture gate checks only `asset.storageAdapter=s3`, `asset.scanner=clamd`, and a non-empty `email.SMTPHost`. `S3SigV4Adapter` permits an omitted endpoint and then defaults to AWS S3. The harness can therefore pass the `minio` gate while configured against a real AWS bucket; the storage drill performs PUT/GET/DELETE against that configured bucket. The SMTP gate similarly accepts any non-empty relay host. The `minio` label is not a target-isolation control.

Until HARN-07 is closed and the owner-side local evidence pack is attached, do not advance to the next production-readiness checkpoint or treat the harness as integration acceptance.

## 2. Repository and change-lineage verification

Current `main` is `c88d53a`. Comparing `677c99b..c88d53a` shows one docs-only commit changing:

- `docs/MEMORY.md`
- `docs/PROGRESS.md`
- `docs/SDD_LEDGER.md`
- `docs/audit/HARNESS/HARNESS-AUDIT.md`

No source or test file changed in the latest closure commit. The four implementation batches remain:

| Batch | Commit | CI run | Result |
|---|---|---:|---|
| HARN-01 + HARN-02 | `5c5188a` | [51819154509](https://github.com/aqrorder-spec/fontmarket/actions/runs/51819154509) | SUCCESS |
| HARN-03 + HARN-06 | `84cf466` (feedback correction `4a5b075`) | [51820627905](https://github.com/aqrorder-spec/fontmarket/actions/runs/51820627905) | SUCCESS |
| HARN-04 | `2c95ef2` | [51821467391](https://github.com/aqrorder-spec/fontmarket/actions/runs/51821467391) | SUCCESS |
| HARN-05 | `677c99b` | [51822283702](https://github.com/aqrorder-spec/fontmarket/actions/runs/51822283702) | SUCCESS |
| Docs/ledger closure | `c88d53a` | [51823116769](https://github.com/aqrorder-spec/fontmarket/actions/runs/51823116769) | SUCCESS |

The docs-only closure commit is accurately separated from implementation. It records four green implementation runs and explicitly retains owner-side evidence/policy work.

## 3. Re-audit of HARN-01..06

### HARN-01 — probe key contract — CLOSED (agent-side)

`HarnessDrill::storageDrill()` now generates `harness/` + `bin2hex(random_bytes(11))` + `.txt`. The 22-character hex segment satisfies the common built-in storage key pattern. Tests assert the captured key against that contract and exercise the real `LocalFilesystemAdapter` round-trip.

### HARN-02 — cleanup — CLOSED (agent-side)

The storage drill records the primary PUT/GET failure, attempts cleanup after every attempted PUT, and requires `delete()` plus a post-delete `exists()` absence check before PASS. Delete exceptions, surviving objects, failed verification, GET failures, and potentially partial PUT failures have regression lanes. A cleanup failure remains FAIL and does not mask the primary failure.

### HARN-03 — posture honesty — PARTIALLY CLOSED; superseded by HARN-07

The `minio` profile now fails fast unless storage selection is `s3`, scanner selection is `clamd`, and SMTP host is non-empty. A smoke run with SKIPs reports PARTIAL rather than PASSED. This closes the original false-green caused by default local/noop posture.

However, the gate verifies adapter *selection*, not the adapter *target*. It does not require the S3 endpoint/bucket, clamd host, or SMTP host to be local harness endpoints. This is the new HARN-07 finding below.

### HARN-04 — ClamAV fail-closed stream — CLOSED (agent-side)

`ClamdAssetScanner::streamFile()` distinguishes `fread() === false` (read error) from `''` (EOF). A read error throws `ScannerUnavailable` before the zero-length INSTREAM terminator. `writeEntireFrame()` retries short writes and fails closed on false/zero writes. The remediation commit documents a deterministic `failread://` stream wrapper and wire-level proof that no terminator is sent after a partial read.

### HARN-05 — Compose healthchecks and image pins — SOURCE-CLOSED; runtime unverified

All images are pinned; MinIO, ClamAV and Mailpit have explicit healthchecks, including the ClamAV 6-minute start period and Mailpit `/mailpit readyz`. The runbook now asks for all three healthy services and documents the MinIO registry/EOL decision.

The plan records YAML structural validation, but no verified `docker compose config`, image pull, healthy startup, or actual drill run is evidenced in CI. Treat Compose/runtime acceptance as owner-side pending, not closed end-to-end.

### HARN-06 — command-level tests — CLOSED (agent-side)

The command has an injectable drill factory and returns the pure verdict mapper's exit code. CI tests cover all-PASS, FAIL, SKIP/PARTIAL, MinIO-profile fail-fast/no-factory invocation, and configured-profile invocation. The mapper has 11 lanes covering posture and verdict decisions. A prior CI-feedback defect in environment snapshot restoration was corrected in `4a5b075`; the subsequent run is green.

## 4. New finding

### HARN-07 — P1: MinIO profile can target production S3/SMTP instead of local harness

**Evidence**

1. `HarnessDrillVerdict::postureGate()` checks only three booleans/labels: storage selection `s3`, scanner selection `clamd`, and non-empty SMTP host.
2. `HarnessDrillCommand::smtpConfiguredFromEnvironment()` treats any non-empty `email.SMTPHost` as configured.
3. `S3SigV4Adapter::fromEnvironment()` treats `asset.s3.endpoint` as optional. `hostHeader()` falls back to `s3.<region>.amazonaws.com` when endpoint is empty.
4. The runbook describes a local MinIO target (`127.0.0.1:9100`, bucket `fontmarket-harness`), but the command gate does not compare runtime configuration with those values.
5. `HarnessDrill::storageDrill()` performs a real PUT/GET/DELETE through the selected adapter. `mailDrill()` sends to `harness-probe@fontmarket.invalid` through the configured SMTP transport.

**Impact**

An operator can invoke `php spark harness:drill minio` in an environment with S3 + clamd + SMTP configured but pointed at external/production services. The command can write/delete a probe object in a production bucket and submit a probe message to a production relay while reporting a MinIO-profile run. This violates local-harness isolation and makes the profile name misleading.

**Required remediation before next checkpoint**

- Add a fail-closed target-isolation gate before any drill factory is invoked.
- For the documented host-run MinIO profile, validate the endpoint scheme/host/port (HTTP + loopback + port 9100), path-style mode, and exact harness bucket `fontmarket-harness` (or use a dedicated explicit harness bucket setting with an allowlist).
- Require clamd host/port to match the local harness endpoint (`127.0.0.1:3310`, or a documented loopback alias).
- Require SMTP host/port to match Mailpit (`127.0.0.1:1025`, or a documented loopback alias), not merely non-empty.
- Reject `CI_ENVIRONMENT=production` for local harness profiles. Keep any real-provider smoke test as a separate, explicitly authorized command/profile with a separate safety contract.
- Add tests proving AWS default endpoint, arbitrary remote S3 endpoint, production SMTP host, remote clamd host, wrong bucket, and production environment all fail before the drill factory is invoked; add positive tests for the documented local configuration.

## 5. CI and verification evidence

Latest head run [51823116769](https://github.com/aqrorder-spec/fontmarket/actions/runs/51823116769) succeeded. Its job steps include install gate, migration inventory/pre/post, migrate all, migrate status, PHPUnit Tests, Security, MySQL 8.4 concurrency, composer audit, and frontend build.

The HARN-05 implementation run [51822283702](https://github.com/aqrorder-spec/fontmarket/actions/runs/51822283702) reports:

- Tests: 1,772; assertions: 8,108; skipped: 35.
- Security: 260 tests; 834 assertions.
- MySQL concurrency: 35 tests; 2,249 assertions.
- Composer audit: no security vulnerability advisories found (workflow explicitly marks this as record-only/non-release-blocking).
- Vite production build succeeded.

The workflow runs MySQL 8.4 and the PHPUnit suites, but does not start `deploy/local-harness/docker-compose.yml`. The `harness:drill PASSED`, FAILED and PARTIAL strings in the CI log are output from command/unit-test scenarios using injected test doubles; they are not evidence of a real MinIO/ClamAV/Mailpit execution. CI's `php spark list` only proves command registration.

## 6. REA map — harness flow

```text
CLI: spark harness:drill [minio]
  -> HarnessDrillCommand::run()
     -> AdapterSelection + SMTP env inspection
     -> HarnessDrillVerdict::postureGate()
        -> NOT_CONFIGURED / exit 1, OR continue
     -> defaultDrillFactory()
        -> AssetServices::storageAdapter(false)
        -> AssetServices::assetScanner(false)
        -> NotificationServices::emailSender()
     -> HarnessDrill::drill()
        -> storage: PUT -> GET -> DELETE -> exists(absence)
        -> scanner: stage EICAR + clean bytes -> ClamdAssetScanner
             -> INSTREAM command -> length-prefixed frames -> terminator -> verdict
        -> mail: SMTP send to reserved .invalid address
     -> HarnessDrillVerdict::resolve()
        -> FAILED / PARTIAL / PASSED -> CLI exit code
```

The current control-flow gate is before adapter factory execution, which is a good seam for HARN-07. The missing dimension is endpoint/target identity and environment isolation, not the presence of the gate itself.

## 7. Superpowers / SDD checkpoint ledger

- **Spec:** Reaudit acceptance spec is the HARN-07 safety invariant: the MinIO profile must only execute against the explicitly configured local harness targets; no remote/production target may be touched.
- **Plan:** implement target-isolation gate test-first; verify red/green for each prohibited target; run full CI; then owner executes Compose + real local drills and attaches evidence.
- **SDD status:** existing repository `PROGRESS.md`, `MEMORY.md`, `SDD_LEDGER.md`, and `HARNESS-AUDIT.md` record HARN-01..06 closure. This audit did not write to the repository. HARN-07 should be added as a new finding and its disposition recorded only after the remediation and verification are complete.
- **Frontend-design / VLM / reference-image comparison:** N/A — backend/CLI/adapter/Compose audit.
- **Scale/measurement:** N/A for HARN-01..07; no performance-path change. Existing FIN-CP02 scale numbers remain synthetic CI measurements, not production SLO evidence.
- **Migration PK/FK/property audit:** N/A — no migration/schema path changed.

## 8. Gate to the next checkpoint

Do not declare the harness production-ready yet. Required sequence:

1. Close HARN-07 with fail-closed local target isolation and regression tests.
2. Run a fresh full CI after the implementation batch.
3. Owner-side: verify `docker compose config`, pull the pinned images from quay.io, start the three services, capture `docker compose ps` with all healthy, execute `php spark harness:drill minio`, and attach the complete evidence pack to `CHECKPOINTS.md`.
4. Complete real-provider verification per `EXTERNAL-INTEGRATION-PLAN` separately; local stand-ins do not prove AWS/production ClamAV/SMTP.
5. Resolve the MinIO stand-in migration decision post-EOL.
6. Continue FIN-CP02 owner-side items: F14, PD-02/PD-03/PD-04, and `PRODUCTION_GAPS_DEFERRED`.

**Current decision: HOLD NEXT CHECKPOINT — HARN-01..06 agent-side code remediation verified; HARN-07 open; local harness and real-provider owner evidence outstanding.**
