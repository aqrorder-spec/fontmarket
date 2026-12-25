# HARNESS Audit Remediation — HARN-01..06 (drill key/cleanup/posture + clamd fail-closed + compose readiness)

- **Batch:** HARNESS-REM (findings HARN-01 (P2), HARN-02 (P2), HARN-03 (P2), HARN-04 (P1 — the security one), HARN-05 (P3), HARN-06 (P3))
- **Date:** 2026-12-26 · **Baseline:** `e53eeb8` (CI [51814809073](https://github.com/aqrorder-spec/fontmarket/actions/runs/51814809073) SUCCESS — the FIN-CP02/F08+F10 closure ledger commit).
- **Source findings:** [docs/audit/HARNESS/HARNESS-AUDIT.md](../audit/HARNESS/HARNESS-AUDIT.md) (the 2026-12-25 harness review, filed verbatim): HARN-01 storage drill key violates both adapters' key contract; HARN-02 cleanup swallowed / unverified; HARN-03 no S3-posture assertion behind a `PASSED` claim; HARN-04 clamd read-error conflation (`false` vs `''`) — a fail-closed violation; HARN-05 compose healthcheck/pinning gaps; HARN-06 no command-level drill test.
- **Discipline:** spec-first + TDD, batched pushes with a fresh CI run per batch (F01–F10 precedent); PHP runtime unavailable locally — CI is the sole executor; every red state is argued in §3 because it cannot be executed locally.

---

## 1. Problem (REA re-verified at `e53eeb8` — line evidence)

1. **HARN-01** — `HarnessDrill.php:80` mints `harness/drill-<16 hex>.txt`: the 22-char filename segment contains a hyphen, but both built-in adapters require `^[a-z0-9-]+/[0-9A-Za-z]{22}\.[a-z0-9]{1,8}$` (`LocalFilesystemAdapter::KEY_PATTERN`, `S3SigV4Adapter::KEY_PATTERN`) and validate the key BEFORE any I/O (`absolutePathOf` / `assertWellFormedKey`). The first `put()` throws `StorageAdapterException::malformedKey` for BOTH adapters — the documented MinIO/S3 drill can never reach the S3 transport, and the default local adapter fails equally.
2. **HARN-02** — `HarnessDrill.php:88-93` catches-and-ignores every `delete()` exception; `:102-105` then reports `PASS` with the `put/read-back/delete` detail even though deletion may have failed; a `get()` that throws after a successful `put()` jumps to the outer catch and never attempts deletion (orphan probes).
3. **HARN-03** — `HarnessDrillCommand` builds the drill via `AssetServices::storageAdapter(false)` but never asserts `AdapterSelection::storageSelection()` (nor the clamd/SMTP postures): a default local posture can print `harness:drill PASSED` — a false-green claim over the MinIO/ClamAV/Mailpit integration profile the runbook promises.
4. **HARN-04 (P1, the security remediation)** — `ClamdAssetScanner::streamFile` loop `while (($chunk = fread($fileHandle, self::CHUNK_SIZE)) !== false && $chunk !== '')` treats a read ERROR (`false`) exactly like EOF (`''`), then sends the zero-length INSTREAM terminator: a partial stream that clamd happens to verdict `stream: OK` becomes `ScanVerdict::PASSED` — an incompletely scanned object marked clean (fail-closed policy violation). The frame write also only checks `fwrite() === false`, not short writes.
5. **HARN-05** — `deploy/local-harness/docker-compose.yml` has a healthcheck for MinIO only; `clamav` and `mailpit` use `:latest` with no healthcheck, so the runbook's "all three services healthy" evidence cannot exist and first-start readiness (ClamAV signature DB download) is nondeterministic.
6. **HARN-06** — only the pure runner is tested (`tests/unit/Common/Harness/HarnessDrillTest.php`); no command-level test drives `harness:drill`'s exit wiring (the exact gap the FIN-CP02 F08/F10 review noted for `ReconcileRefundsCommand` too).

## 2. Fix design (batched)

**Batch 1 — HARN-01 + HARN-02 (`Common\Harness\HarnessDrill`):**

1. The probe key becomes `harness/<22 hex>.txt` — `bin2hex(random_bytes(11))`, 22 hex characters, NO hyphen: the server-minted filename shape both adapters' `KEY_PATTERN` accepts. Adapter-level validation stays as defense in depth (unchanged).
2. `storageDrill()` restructured so that cleanup ALWAYS runs once `put` was attempted and PASS requires a VERIFIED absence:
   - primary failures (put refused / read-back exception / mismatch) are recorded, never masked; the cleanup outcome is appended to the detail, never replaces the primary;
   - `verifyCleanup()` = `delete()` + post-delete `exists()` check; a delete exception, a surviving object, or an `exists()` failure each return a cleanup-failure reason;
   - verdict mapping: primary failure → FAIL (cleanup note appended); round-trip OK but cleanup not verified → **FAIL — never a full PASS** ("a PASS here would be a false green"); round-trip OK + verified absence → PASS with the `delete-verified` detail.

**Batch 2 — HARN-03 + HARN-06 (pure verdict mapper + thin command):** the exit contract leaves the wrapper and lives in `Common\Harness\HarnessDrillVerdict` (the `ReconcileRefundsExitCode` convention — decisions in a tested Application-layer mapper, the CLI delegates):

1. `postureGate(profile, storageSelection, scannerSelection, smtpConfigured): ?self` — fail-fast integration-profile gate: `spark harness:drill minio` REQUIRES `asset.storageAdapter=s3` + `asset.scanner=clamd` + non-empty `email.SMTPHost` BEFORE any drill executes (a missing posture is a `NOT_CONFIGURED` verdict, exit 1, and the drill factory is never invoked); unknown profile names fail closed the same way. `null` = no profile requested (default smoke run) or the posture satisfies the gate.
2. `resolve(report): self` — the honest verdict over a completed run: `FAILED` (exit 1) any FAIL — fail-closed, unchanged; `PARTIAL` (exit 0) no FAIL but some SKIP — nothing configured to drill, honest, never a failure, and the summary SAYS PARTIAL (a default local posture can never again claim the full posture); `PASSED` (exit 0) only when all three drills ran green.
3. `HarnessDrillCommand::run(): int` returns the exit code (the F10 precedent — CI4 uses an `int` return from `run()` as the command exit), prints the per-drill lines unchanged, colors the summary by verdict, and gains a public `?Closure $drillFactory` seam (null → the production factory over the real configured services) — the HARN-06 command-level test injects doubles and asserts the exit wiring.
4. Runbook §3 documents the two invocations (`spark harness:drill` smoke/PARTIAL-honest; `spark harness:drill minio` full-posture gate) and the 0/1 contract.

**Batch 3 — HARN-04 (`ClamdAssetScanner`):**

1. The read loop discriminates the two `fread` outcomes: `''` = EOF (loop exits, terminator follows); `false` = read ERROR → `ScannerUnavailable::unreachable('staging file read failed mid-stream …')` BEFORE the terminator is ever sent — an incomplete stream can no longer receive a clean verdict. The red proof (§3) uses a stream wrapper whose `stream_read` returns `false` — the PHP 8.4 source path `php_userstreamop_read` (`IS_FALSE` → `return -1`) → `php_stream_read_to_str` (`read < 0` → NULL) → `fread()` RETURN_FALSE — verified against the php-src `PHP-8.3/8.4` sources so the test is deterministic, not timing-dependent.
2. Every frame write (INSTREAM command, chunk frames, zero terminator) goes through `writeEntireFrame()`: loop until the full frame is sent; `fwrite` false/0 → `unreachable('failed to stream scan bytes …')`. Short writes are retried, dead writes fail closed.
3. Existing protocol lanes (ok/infected/hang/garbage/drop + byte-exactness) are unchanged behavior — they must stay green.

**Batch 4 — HARN-05 (compose):** real, verified pins + explicit healthchecks (image-native probes):

| Service | Image (pinned, verified 2026-12-26) | Healthcheck |
|---|---|---|
| minio | `quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z` (the FINAL community release; Docker Hub `minio/minio` was removed after the Feb-2026 project archive — quay.io is the official remaining registry) | unchanged (`mc ready local`) |
| createbuckets | `quay.io/minio/mc:RELEASE.2025-08-13T08-35-41Z` (last mc release) | n/a (one-shot) |
| clamav | `clamav/clamav:1.5.5-debian13-slim` (Hub tags API + `Cisco-Talos/clamav-docker` 1.5 Dockerfile: ships `clamdcheck.sh`, image-native HEALTHCHECK `--start-period=6m CMD clamdcheck.sh`) | explicit `clamdcheck.sh`, `start_period: 6m` (signature DB download), `interval: 30s`, `timeout: 15s`, `retries: 5` |
| mailpit | `axllent/mailpit:v1.35.1` (2026-12-13 release; alpine-based; image-native HEALTHCHECK `CMD ["/mailpit","readyz"]` per its Dockerfile) | explicit `/mailpit readyz`, `start_period: 10s`, `interval: 15s`, `timeout: 5s`, `retries: 12` |

YAML is structurally validated in the sandbox (Python parse, no docker available); `docker compose config` + the actual healthy-start + the drill run stay owner-side (CI never runs compose — recorded honestly, never implied). Runbook §1 gains the wait-until-healthy instruction (MinIO EOL note: registry choice recorded; migrating the stand-in is an owner decision, out of scope).

**Zero schema paths.** PK/FK property audit (standing instruction): N/A — no migration or schema path is touched by any batch; migrations:gate manifest + Schema Contract Matrix unchanged.

## 3. TDD plan (red → green; red states argued — no local PHP)

1. **Batch 1 tests (`HarnessDrillTest` additions):**
   - key-contract lane: a recording double captures the `put()` key; assert it matches `^[a-z0-9-]+/[0-9A-Za-z]{22}\.[a-z0-9]{1,8}$` (the adapters' documented contract) — red at baseline (the hyphenated key fails the regex);
   - real-adapter lane: the storage drill through a REAL `LocalFilesystemAdapter` (temp base dir) PASSES (round-trip + delete-verified) — red at baseline (malformedKey refusal);
   - cleanup lanes: delete-exception → FAIL naming the delete failure; surviving object → FAIL naming `still present after delete`; GET-exception-after-PUT → FAIL with the read-back primary AND the probe deleted (delete attempted); PUT-exception → FAIL AND cleanup attempted (the partial-write case); happy path → PASS + the double holds no probe keys.
2. **Batch 2 tests:** `HarnessDrillVerdictTest` (postureGate: no profile → null; full posture → null; local storage / noop scanner / no SMTP → NOT_CONFIGURED exit 1 naming the missing keys; unknown profile → fail closed. resolve: all-PASS → PASSED/0; any-FAIL → FAILED/1 (dominates SKIP); SKIP-mix → PARTIAL/0 with a summary that never claims PASSED) + `HarnessDrillCommandTest` (command-level, HARN-06): all-PASS → 0; FAIL → 1; SKIP-mix → 0; `['minio']` under a forced default posture → 1 with the drill factory NEVER invoked (fail-fast asserted via an invocation counter).
3. **Batch 3 test:** `ClamdAssetScannerTest` mid-stream-read-error lane: fake clamd in `ok` mode (it WOULD verdict OK for whatever it received) + a `failread://` staging stream that returns one partial chunk then `false` → `ScannerUnavailable` (red at baseline: the old loop treats `false` as EOF, sends the terminator, returns PASSED — the exact HARN-04 vulnerability); plus the partial-bytes evidence: the fake server's `.received` payload equals exactly the first chunk (the terminator never fired; verdict never returned).
4. **Batch 4:** compose diff + YAML structural validation (no PHP-testable path); runbook updated; owner-side execution recorded as such.

## 4. Acceptance criteria

1. Every batch lands with its own CI run GREEN (Tests + Security + MysqlConcurrency zero skips + feature + migrations:gate PASSED + composer audit clean); the final closure commit records the run ids.
2. HARN-01: the storage drill reaches the real local adapter and round-trips byte-exactly; the generated key satisfies both adapters' public key contract (adapter validation retained as defense in depth). HARN-02: all five audit acceptance lanes green; no PASS on an unverified deletion.
3. HARN-03: a default config can never claim the full posture (PARTIAL honesty); the minio profile fails fast when the posture is not s3+clamd+SMTP. HARN-06: command-level tests cover PASS / FAIL / SKIP-mix / NOT_CONFIGURED exits exactly.
4. HARN-04: any read error before the complete stream is sent yields `ScannerUnavailable`, never `ScanVerdict::PASSED`; the write path sends full frames or fails closed; the existing six protocol lanes stay green.
5. HARN-05: compose pins all four images to verified tags; all three long-running services have explicit image-native healthchecks; YAML validates structurally; the runbook's evidence section is achievable (`ps` can now show three healthy).
6. Audit trail: HARNESS-AUDIT.md gains the remediation addendum; PROGRESS/MEMORY/SDD ledger rows recorded; findings marked CLOSED (owner-side remainder stated, never implied by agent greens).

## 5. Out of scope (owner-side, never implied)

Executing the local harness itself (docker compose up + `spark harness:drill minio` against real MinIO/ClamAV/Mailpit — CI never runs compose; the audit's evidence tiers above MOCK-CONTRACT remain owner-side); `docker compose config` CLI validation; the quay.io pull verification; real-provider verification (EXTERNAL-INTEGRATION-PLAN); migrating the MinIO stand-in post-EOL (registry pin recorded here); MinIO console/mc pin policy beyond the harness scope; HARN-06's sibling gap on `ReconcileRefundsCommand` (recorded in the audit; separate future batch if authorized); PRODUCTION_GAPS_DEFERRED list unchanged.

## 6. Evidence plan + honesty notes

- **Skills applicability (standing instructions):** frontend-design / VLM / reference-image comparison — N/A (backend/CLI/compose; the audit itself records this); webfetch/WebSearch — USED for §2 Batch 4 tag verification (GitHub Releases API, Docker Hub tags API, `Cisco-Talos/clamav-docker` + `axllent/mailpit` Dockerfiles, php-src `userspace.c`/`file.c`/`streams.c` for the fread-false proof; MinIO EOL corroboration: docker.com ELS blog, chainguard, Docker Hub removal reports); scale/measurement — N/A (no perf-path change; the FIN-CP02 measurement lanes run unchanged); context7/Codex docs — CI4 exit-code contract already evidenced by the F10 precedent (CI green with an int-returning `run()`).
- Local PHP lane unavailable all session (F01–F10 precedent): red states argued in §3; CI is the sole executor. Push at batch completion; monitor each run to GREEN; record run ids in the closure ledger.
- The `failread://` wrapper lane is deterministic by construction (verified against php-src, not by luck of timing) — it asserts the invariant (read error → unavailable, never a clean verdict), per the F01 lesson: never a timing-dependent assertion.
