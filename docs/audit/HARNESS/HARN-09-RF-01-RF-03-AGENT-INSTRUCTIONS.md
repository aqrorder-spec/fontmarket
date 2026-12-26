# Agent Work Order --- HARN-09 Runtime Proof Hardening (RF-01--RF-03)

**Repository:** `aqrorder-spec/fontmarket`\
**Audit baseline:** `91b2748ae9583a85b1e4619894de1b0ec4149773`\
**Audit date:** 2026-12-26 (Asia/Jakarta)\
**Priority:** P2 hardening required before treating the HARN-09 runtime
matrix as reliable closure evidence\
**Mode:** test-first remediation; local/test credentials only; no
production credentials\
**Scope:** HARN-09 workflow, runtime proof script, HARN-09-specific
Compose override, evidence artifact, and append-only audit
documentation.

------------------------------------------------------------------------

## 1. Mission

Remediate the three findings discovered during the HARN-09 workflow
re-audit:

  ------------------------------------------------------------------------
  Finding                                   Priority Summary
  --------------------- ---------------------------- ---------------------
  H09-RF-01                                       P2 Compose
                                                     `container_name`
                                                     values are global and
                                                     defeat reliable
                                                     isolation between
                                                     concurrent or
                                                     pre-existing Compose
                                                     projects.

  H09-RF-02                                       P2 The current positive
                                                     and negative
                                                     dependency checks do
                                                     not sufficiently
                                                     prove that the
                                                     initializer is held
                                                     until MinIO is
                                                     healthy, or remains
                                                     unstarted when MinIO
                                                     is unhealthy.

  H09-RF-03                                       P2 The evidence artifact
                                                     does not guarantee a
                                                     machine-readable
                                                     result for every
                                                     matrix case and can
                                                     omit useful
                                                     diagnostics,
                                                     especially when the
                                                     runtime matrix is
                                                     skipped or fails
                                                     early.
  ------------------------------------------------------------------------

Deliver a hardened, reproducible runtime proof lane. Do not change the
MinIO healthcheck, image tags, storage configuration, application
behavior, or any previously closed harness contract.

**Important distinction:** these are weaknesses in the *proof harness*,
not proof that the MinIO healthcheck itself is defective. Do not modify
the healthcheck based on these findings.

## 2. Immutable boundaries

### 2.1 HARN-01 through HARN-08 are frozen

Do not reopen, edit, refactor, rename, or weaken any HARN-01--08
implementation, test, workflow, script, contract, or evidence.

Preserve: - HARN-01 generated storage probe key contract. - HARN-02
cleanup and verified absence. - HARN-03 full-profile posture and honest
partial verdict. - HARN-04 ClamAV stream-read failure behavior. -
HARN-05 pinned local service images and healthcheck policy. - HARN-06
command verdict and factory test seam. - HARN-07 target isolation and
no-factory-on-denial invariant. - HARN-08 shared canonical
`S3Endpoint::parse()` contract.

Before changes:

``` bash
git status --short
git rev-parse HEAD
git diff --name-status 16adb7a4e1e603245868299908482e7471f0a2e6..HEAD
```

After changes, prove the changed-file list is limited to the allowed
HARN-09 paths plus append-only HARN-09 audit documentation. If a shared
file contains HARN-01--08 history, append a dated section; do not
rewrite prior sections.

### 2.2 Forbidden changes

Do not: - change `deploy/local-harness/docker-compose.yml` healthcheck
command or timing; - change pinned MinIO server/client image tags or
substitute an unapproved registry/image; - change MinIO bucket name,
ports, credentials contract, endpoint, path-style or HTTP posture; -
remove or weaken `depends_on: condition: service_healthy`; - change
ClamAV or Mailpit configuration; - change HARN-01--08 tests, scripts,
workflows, or semantics; - add production credentials or request the
user to provide them; - print tokens, passwords, authorization headers,
or environment secrets to logs; - commit, push, deploy, or create
releases unless explicitly authorized.

If exact pinned images cannot be acquired, report runtime as
`BLOCKED — REGISTRY ACCESS`; never substitute a different image just to
obtain a green result.

## 3. Required repository reconnaissance

Do not assume filenames or current content. Inspect:

``` bash
git status --short
git rev-parse HEAD
sed -n '1,260p' .github/workflows/harness-harn09.yml
sed -n '1,320p' scripts/harness/harn09-compose-proof.sh
sed -n '1,260p' deploy/local-harness/docker-compose.yml
sed -n '1,240p' docs/runbooks/LOCAL-INTEGRATION-HARNESS.md
tail -n 240 docs/audit/HARNESS/HARNESS-AUDIT.md
```

Also inspect: - existing workflow artifact upload/download
conventions; - Docker Compose version available in CI; - existing shell
test/lint conventions; - all references to fixed container names; -
current `GITHUB_STEP_SUMMARY` outcome logic; - registry probe behavior
and secret availability checks.

Record exact files and line ranges to be changed. Do not assume the
repository still matches this audit snapshot.

## 4. H09-RF-01 --- eliminate global container-name collisions

### Finding

The runtime script uses a unique Compose project name, but the base
Compose file declares fixed `container_name` values such as
`fontmarket-minio`, `fontmarket-minio-init`, `fontmarket-clamav`, and
`fontmarket-mailpit`.

Compose project names do not namespace explicit `container_name` values.
Two projects can collide, and HARN-09 can inspect or affect a container
belonging to another local run.

### Required behavior

1.  Create a HARN-09-only Compose override file in a dedicated temporary
    directory.
2.  Override each service's `container_name` with a deterministic
    run-scoped value. Include at least `minio` and `createbuckets`;
    include other services if the proof starts them.
3.  Derive names from a sanitized, bounded run identifier and enforce
    Docker naming constraints.
4.  Use resolved names consistently for inspect, health polling,
    restart, logs, cleanup, and negative-control project.
5.  Keep normal and negative project names distinct.
6.  Use `docker compose -p "$PROJECT" -f "$COMPOSE_FILE" -f "$OVERRIDE"`
    consistently for every operation.
7.  Cleanup only resources created by this invocation. Never target the
    default developer project or its volumes.
8.  Cleanup must run on success, failure, signal, and early exit. Report
    cleanup failure without hiding the primary failure.

### Test-first requirements

Add tests using existing repository conventions: - unsupported run-ID
characters are normalized safely; - names are unique between normal and
negative projects; - names remain within Docker limits; - generated
override contains all required service names; - inspect/restart/cleanup
use generated names; - no command targets `fontmarket-local-harness`; -
two independent run IDs have no shared container names.

### Example design (adapt; do not copy blindly)

``` bash
RUN_KEY="$(printf '%s' "${GITHUB_RUN_ID:-local}" | tr -cd 'a-zA-Z0-9_-')"
RUN_KEY="${RUN_KEY:0:24}"
PROJECT="fontmarket-harn09-${RUN_KEY}"
NEG_PROJECT="${PROJECT}-neg"

TMP_DIR="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/harn09.XXXXXX")"
OVERRIDE="${TMP_DIR}/compose.override.yml"
NEG_OVERRIDE="${TMP_DIR}/compose.negative.yml"
```

Generate valid YAML safely. Prefer an existing YAML encoder or a
checked-in template with validated substitutions. Do not interpolate
untrusted strings into YAML without escaping.

### Acceptance criteria RF-01

-   [ ] Normal and negative projects have unique run-scoped container
    names.
-   [ ] Two concurrent run IDs produce no shared container names.
-   [ ] No fixed global container name is inspected, restarted, or
    removed.
-   [ ] Cleanup targets only invocation-owned projects.
-   [ ] Existing local harness project and volumes remain untouched.
-   [ ] HARN-01--08 paths and semantics remain unchanged.

## 5. H09-RF-02 --- prove dependency gating with state and timing evidence

### Finding

The positive proof starts MinIO, waits until it is healthy, and only
then starts `createbuckets`. This proves the initializer can run after
health, but does not fully prove Compose withheld it until the health
condition was met.

The negative control checks the exit code of
`docker compose up createbuckets`; it does not independently assert that
the initializer container was never started or did not execute its
entrypoint.

### Required positive scenario

Create a fresh isolated Compose project and start both services in one
operation:

``` bash
dc up -d minio createbuckets
```

Capture timestamped observations at a bounded polling interval: - MinIO
container state and health status; - initializer container state; -
initializer `StartedAt` / start timestamp; - MinIO healthy transition
timestamp from Docker health log/state; - initializer exit code and logs
after completion.

Assertions: 1. Initializer must not be observed as started while MinIO
is not healthy. 2. MinIO must become healthy within a bounded timeout.
3. Initializer must subsequently start and exit successfully. 4.
Initializer logs must contain the expected success marker. 5. Bucket
verification and anonymous policy checks must pass. 6.
Restart/persistence proof remains intact.

Avoid relying on a single polling sample as the only evidence. Use
Docker event timestamps where available, supplemented by inspect state
and logs. If event capture is unavailable, report the limitation and do
not claim stronger temporal proof than collected evidence supports.

### Required negative-control scenario

Use a separate project and unique container names. Override MinIO
healthcheck to a deterministic failing command and start MinIO plus
`createbuckets` together.

Assertions: 1. MinIO reaches `unhealthy` within a bounded timeout. 2.
Initializer remains in `created`/waiting state or has no `StartedAt`,
according to actual Docker/Compose behavior. 3. Initializer entrypoint
success marker is absent. 4. Initializer has not created the bucket. 5.
Compose command exit code alone is not the assertion. 6. Test fails if
initializer starts or executes while MinIO remains unhealthy.

Use bounded timeouts and terminate the waiting Compose command safely.
Process termination must not mutate the main proof project.

### Evidence requirements

Write JSON or JSONL containing: - observation timestamp (UTC
ISO-8601); - project name; - service name; - container name; - container
state; - health state; - `StartedAt` when available; - exit code when
available; - assertion ID and result.

Do not record secret environment values.

### Acceptance criteria RF-02

-   [ ] Positive test starts MinIO and initializer together.
-   [ ] Evidence shows initializer start after MinIO healthy.
-   [ ] Initializer exits 0 and success marker exists.
-   [ ] Bucket and anonymous policy assertions pass.
-   [ ] Restart/persistence assertion passes.
-   [ ] Negative test uses distinct project and names.
-   [ ] Negative test proves initializer did not start/execute while
    MinIO unhealthy.
-   [ ] Negative test verifies absence of success marker and bucket side
    effect.
-   [ ] All waits and subprocesses are bounded and safely cleaned up.
-   [ ] Evidence does not overstate what polling/event data proves.

## 6. H09-RF-03 --- complete, durable, machine-readable evidence pack

### Finding

The workflow's artifact upload expects rendered Compose contract and
registry probe, but the live matrix may be skipped before creating its
proof log. The artifact can omit explicit blocked/skipped state and
useful diagnostics.

A missing log must never be interpreted as a pass, and workflow success
must never imply runtime success.

### Required evidence layout

Create a dedicated directory, for example:

``` text
build/harn09-evidence/
  manifest.json
  compose-rendered.json
  registry-probe.log
  runtime-status.json
  live-proof.log
  image-inspect.log
  healthcheck-log.json
  dependency-observations.jsonl
  initializer.log
  bucket-verification.log
  restart-verification.log
  negative-control.log
  cleanup.log
```

Adapt names to project conventions, but `manifest.json` must always
exist.

### Manifest schema

At minimum:

``` json
{
  "schema_version": 1,
  "repository": "aqrorder-spec/fontmarket",
  "commit": "<full git SHA>",
  "workflow_run_id": "<run id or local>",
  "created_at": "<UTC ISO-8601>",
  "static_contract": {"status": "PASS", "details": []},
  "registry": {
    "status": "AVAILABLE",
    "images": []
  },
  "runtime": {
    "status": "BLOCKED",
    "reason_code": "REGISTRY_ACCESS_DENIED",
    "tests": {
      "H09-T01": "BLOCKED",
      "H09-T02": "BLOCKED",
      "H09-T03": "BLOCKED",
      "H09-T04": "BLOCKED",
      "H09-T05": "BLOCKED",
      "H09-T06": "BLOCKED",
      "H09-T07": "BLOCKED",
      "H09-T08": "BLOCKED",
      "H09-T10": "BLOCKED"
    }
  },
  "disposition": "STATIC_ONLY_RUNTIME_BLOCKED",
  "cleanup": {"status": "NOT_RUN"}
}
```

Implement valid JSON and deterministic fields. The example shows one
possible blocked state; generate statuses based on actual execution.

### Status rules

-   Registry denied before runtime: each runtime test is `BLOCKED` or
    `SKIPPED` with explicit reason `REGISTRY_ACCESS_DENIED`; never PASS.
-   A test not reached because an earlier test failed: `NOT_RUN` with a
    reason.
-   A test intentionally not scheduled: `SKIPPED` with a reason.
-   An executed assertion that failed: `FAIL`.
-   Only executed and satisfied assertions may be `PASS`.
-   If registry is denied, disposition must be
    `STATIC_ONLY_RUNTIME_BLOCKED`, not `VERIFIED`.
-   `VERIFIED` requires every applicable live test to execute and pass,
    plus required local harness drill evidence where the HARN-09 plan
    requires it.
-   Workflow CI status and release disposition are separate fields.
-   Missing evidence files must be listed as absent, not silently
    omitted.

### Always-run behavior

1.  Initialize evidence directory and manifest before registry probing.
2.  Always write registry probe result, including errors and denial.
3.  Always write `runtime-status.json` and `live-proof.log`, even when
    matrix is not scheduled.
4.  Use an `if: always()` upload step so artifacts upload after failure
    or skip where GitHub Actions permits.
5.  Upload the entire evidence directory, not a brittle list of expected
    files.
6.  Use `if-no-files-found: error` after initialization, so broken
    evidence setup is not silently green.
7.  Set artifact retention according to repository policy.
8.  Add checksums if repository tooling supports them.
9.  Sanitize logs; never dump the full environment.
10. Generate `GITHUB_STEP_SUMMARY` from the manifest with separate
    static, registry, runtime, cleanup, and release statuses.

### Workflow wording correction

Replace ambiguous text such as:

``` text
registry denied — recorded, not release-blocking
```

with:

``` text
registry denied — CI evidence lane completed; HARN-09 runtime remains BLOCKED.
This is NOT a CI-job failure, but the HARN-09 release gate remains OPEN.
```

Do not let `continue-on-error`, `if: always()`, or a successful summary
step mask a runtime failure. Preserve actual runtime status in the
artifact and audit record.

### Acceptance criteria RF-03

-   [ ] Evidence directory and manifest initialized before registry
    probe.
-   [ ] Manifest includes every required H09 test ID.
-   [ ] Registry probe always produces a file and structured status.
-   [ ] Runtime status and live-proof log exist for
    blocked/skipped/not-run cases.
-   [ ] Runtime diagnostics upload on success and failure.
-   [ ] Upload runs with `if: always()` and errors if evidence directory
    is unexpectedly absent.
-   [ ] Missing files are explicitly represented.
-   [ ] Summary distinguishes CI job status from release gate status.
-   [ ] Registry denial leaves HARN-09 OPEN/BLOCKED.
-   [ ] No secret material is logged or uploaded.

## 7. Test-first implementation order

### Phase 0 --- baseline and guard tests

1.  Record clean/dirty worktree and full HEAD SHA.
2.  Add failing tests for RF-01, RF-02, RF-03.
3.  Prove they fail against the current implementation for the intended
    reasons.
4.  Confirm test additions do not touch HARN-01--08.

### Phase 1 --- RF-01

1.  Implement run-scoped Compose override generation.
2.  Route every project command through the generated override.
3.  Replace hard-coded container references with generated names.
4.  Add safe cleanup and concurrency tests.
5.  Run RF-01 tests.

### Phase 2 --- RF-02

1.  Implement positive concurrent startup observation.
2.  Implement negative healthcheck control with state and entrypoint
    assertions.
3.  Add bounded polling and process cleanup.
4.  Run RF-02 tests against local Docker runtime when available.
5.  If Docker is unavailable, mark runtime tests
    `BLOCKED — DOCKER RUNTIME UNAVAILABLE`; do not simulate a pass.

### Phase 3 --- RF-03

1.  Initialize manifest and evidence files before external prerequisite
    checks.
2.  Record every test status explicitly.
3.  Add always-run artifact upload and manifest-derived summary.
4.  Test denied registry, available registry, runtime failure, skipped,
    and not-run branches with controlled fixtures/mocks.
5.  Ensure branch logic cannot convert failure into pass.

### Phase 4 --- full regression

Run after focused tests pass:

``` bash
php vendor/bin/phpunit --testsuite Tests
php vendor/bin/phpunit --testsuite Security
php vendor/bin/phpunit --testsuite MysqlConcurrency
php spark migrations:gate inventory
php spark migrations:gate pre
php spark migrations:gate post
composer audit
npm run build
```

Also run shell lint/ShellCheck if installed, YAML validation,
`docker compose config` for base plus HARN-09 overrides, HARN-09 script
tests, and the live runtime matrix only when exact pinned images are
accessible.

Do not claim a test ran if its toolchain or Docker runtime was
unavailable.

## 8. CI and registry handling

Exact pinned images:

``` text
quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z
quay.io/minio/mc:RELEASE.2025-08-13T08-35-41Z
```

Attempt anonymous pull first. If denied: - do not substitute an
unapproved mirror; - do not change image tags; - do not request
production credentials; - do not ask the user to paste credentials into
chat; - use repository secrets only if the owner independently
configures them; - never print secret values; - record
`BLOCKED — REGISTRY ACCESS`; - keep HARN-09 OPEN.

The workflow may complete successfully as an evidence-recording job
while HARN-09 runtime remains open. State this distinction explicitly.

## 9. Audit and documentation updates

Append a dated section to: - `docs/audit/HARNESS/HARNESS-AUDIT.md`; -
any HARN-09-specific evidence ledger currently used.

Update the runbook only if needed to explain the hardened proof process.
Do not rewrite prior HARN-01--08 history.

For each RF finding, record ID/priority, root cause, exact files
changed, test IDs and commands, before/after results, CI run URL and
commit SHA, artifact URL and manifest, remaining owner action, and
disposition (`VERIFIED`, `FIXED-CI`, `BLOCKED`, or `NOT RUN`).

Keep the registry owner prerequisite visible. Local runtime is not
production-provider verification.

## 10. Final acceptance gate

-   [ ] RF-01 focused tests pass.
-   [ ] RF-02 focused tests pass.
-   [ ] RF-03 branch/manifest tests pass.
-   [ ] HARN-09 workflow is green without masking failures.
-   [ ] Evidence artifact is complete and manifest is valid.
-   [ ] Main CI regression suites pass.
-   [ ] HARN-01--08 implementation/workflow/test paths are byte-for-byte
    unchanged.
-   [ ] No forbidden Compose posture or image changes were made.
-   [ ] No production credentials were requested or exposed.
-   [ ] HARN-09 remains OPEN/BLOCKED if exact-image runtime proof did
    not execute.

A green workflow alone is not sufficient to close HARN-09.

## 11. Required final agent report

``` text
HARN-09 RF-01..RF-03 RESULT: FIXED-CI / PARTIAL / BLOCKED / FAILED

Repository:
Base HEAD:
Final HEAD:
Worktree before:
Worktree after:

RF-01:
  tests:
  container names:
  concurrency/isolation evidence:
  cleanup evidence:

RF-02:
  positive dependency proof:
  negative dependency proof:
  observation artifact:
  limitations:

RF-03:
  manifest path:
  manifest validation:
  artifact URL:
  blocked/skipped/failure branch tests:

CI:
  HARN-09 workflow run:
  Main CI run:
  PHPUnit Tests:
  PHPUnit Security:
  PHPUnit MysqlConcurrency:
  migration gates:
  Composer audit:
  frontend build:

HARN-01–08 unchanged: YES/NO
Compose healthcheck/image posture unchanged: YES/NO
Secrets exposed: YES/NO
HARN-09 runtime disposition: VERIFIED / OPEN-BLOCKED / FAILED
Remaining owner actions:
Files changed:
Commit/push performed: NO (unless explicitly authorized)
```

## 12. Agent execution instruction

Proceed autonomously through repository inspection, test design,
implementation, and local/CI validation within these boundaries. Do not
stop to ask for credentials. If registry or Docker access prevents
runtime proof, finish safe agent-side hardening, create complete blocked
evidence, and clearly identify the owner-side action required to resume.

**Do not reopen HARN-01--08. Do not change the MinIO healthcheck
speculatively. Do not equate CI green with runtime verified.**
