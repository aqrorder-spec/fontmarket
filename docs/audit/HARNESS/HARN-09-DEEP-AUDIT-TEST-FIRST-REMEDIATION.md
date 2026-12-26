# HARN-09 --- Deep Audit & Test-First Remediation Plan

## FontMarket local integration harness: MinIO image, healthcheck, Compose dependency graph

-   **Repository:** `aqrorder-spec/fontmarket`
-   **Target file:** `deploy/local-harness/docker-compose.yml`
-   **Related runbook:** `docs/runbooks/LOCAL-INTEGRATION-HARNESS.md`
-   **Audit date:** 2026-12-26 (Asia/Jakarta)
-   **Scope:** HARN-09 only. HARN-01--HARN-08 are frozen and must not be
    modified.
-   **Audit mode:** source review + upstream reference review +
    prescribed reproducible runtime proof. No repository files were
    changed and no Docker runtime was executed during this audit.

------------------------------------------------------------------------

## 1. Executive summary

### Current conclusion

**HARN-09 is a valid high-priority verification target, but the
suspected defect is not yet proven.** The current Compose file defines
this MinIO healthcheck:

``` yaml
healthcheck:
  test: ["CMD", "mc", "ready", "local"]
```

The `createbuckets` service uses a separate `quay.io/minio/mc` image and
configures an alias named `harness` inside that one-shot container. That
alias is not automatically shared with the MinIO container. However,
this observation alone does **not** prove that `mc ready local` fails:
the MinIO server image may itself ship an `mc` executable and a
preconfigured `local` alias.

This distinction matters. Docker executes a `CMD` healthcheck *inside
the container being checked*. Compose does not execute the command in
the `createbuckets` container, nor does it inherit that container's
filesystem or MinIO Client configuration. Docker's Compose healthcheck
contract documents this container-local execution model \[1\].

MinIO's upstream Compose example also uses
`["CMD", "mc", "ready", "local"]` on a MinIO server service \[2\]. This
is evidence that the pattern is intentional in at least some MinIO image
builds; it is **not sufficient proof** that the exact pinned image in
FontMarket (`quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z`) contains
the executable and alias required by the check.

Therefore, do not change the healthcheck merely because the `mc` binary
is not declared in this Compose file. First inspect and execute the
exact image.

### Provisional finding

  -----------------------------------------------------------------------
  Field                               Assessment
  ----------------------------------- -----------------------------------
  ID                                  HARN-09

  Severity                            P1 candidate; downgrade to P2 if it
                                      is only a
                                      reproducibility/diagnostic issue

  Component                           MinIO image + container
                                      healthcheck + `createbuckets`
                                      dependency

  Suspected failure                   `mc` executable missing, `local`
                                      alias absent, or health command
                                      incompatible with pinned image

  Confirmed from repository source    `minio` healthcheck invokes
                                      `mc ready local`; `createbuckets`
                                      configures `harness` in its own
                                      container

  Not yet confirmed                   Exact pinned image contents,
                                      default `local` alias, healthcheck
                                      exit code, Compose runtime behavior

  Release decision                    HOLD until the exact image check
                                      and full dependency path are proven
  -----------------------------------------------------------------------

**Important correction to the preliminary suspicion:** upstream MinIO
Compose uses the same healthcheck form \[2\]. Consequently, the finding
must remain *unconfirmed* until the exact pinned image is tested. Do not
describe it as a proven MinIO defect in audit summaries.

------------------------------------------------------------------------

## 2. Evidence reviewed

### 2.1 Repository evidence

The reviewed `deploy/local-harness/docker-compose.yml` contains:

``` yaml
services:
  minio:
    image: quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z
    command: server /data --address :9000 --console-address ":9001"
    # ...
    healthcheck:
      test: ["CMD", "mc", "ready", "local"]
      interval: 10s
      timeout: 5s
      retries: 12

  createbuckets:
    image: quay.io/minio/mc:RELEASE.2025-08-13T08-35-41Z
    depends_on:
      minio:
        condition: service_healthy
    entrypoint: >
      /bin/sh -c "
      mc alias set harness http://minio:9000 ... &&
      mc mb --ignore-existing harness/fontmarket-harness &&
      mc anonymous set none harness/fontmarket-harness &&
      echo 'harness bucket ready'
      "
```

The key fact is that `minio` and `createbuckets` are separate
containers. The alias created by `mc alias set harness ...` is scoped to
the `createbuckets` container's filesystem/configuration. It cannot
create an alias in the MinIO container.

The Compose dependency is also explicit: `createbuckets` waits for
`minio` to become `service_healthy`. If the MinIO healthcheck never
succeeds, bucket initialization does not start. Compose documents
`service_healthy` as waiting for the dependency's healthcheck to pass
\[3\].

The runbook then asks the operator to wait for MinIO, ClamAV, and
Mailpit to be healthy before running `php spark harness:drill minio`.

### 2.2 Upstream and platform references

1.  **Docker Compose healthcheck specification** --- the healthcheck
    command is executed for the service container being checked; valid
    forms include `CMD` and `CMD-SHELL`.\
    https://docs.docker.com/reference/compose-file/services/#healthcheck

2.  **MinIO upstream Compose example** --- uses
    `test: ["CMD", "mc", "ready", "local"]` on MinIO server services.
    This is a strong counter-indicator against assuming the pattern is
    inherently invalid.\
    https://github.com/minio/minio/blob/master/docs/orchestration/docker-compose/docker-compose.yaml

3.  **Docker Compose startup order** --- `condition: service_healthy`
    waits for the dependency's healthcheck.\
    https://docs.docker.com/compose/how-tos/startup-order/

4.  **MinIO Client documentation** --- `mc` is a separate client tool;
    connecting to an S3-compatible service normally requires an alias
    configuration.\
    https://minio.github.io/mc/

5.  **MinIO repository connectivity guidance** --- demonstrates setting
    an alias with `mc alias set local ...` before using that alias for
    admin and bucket operations.\
    https://github.com/minio/minio#test-minio-connectivity

6.  **MinIO Client command reference** --- `mc ready` checks cluster
    readiness.\
    https://github.com/minio/mc

### 2.3 Evidence classification

  -----------------------------------------------------------------------
  Claim                   Evidence type           Result
  ----------------------- ----------------------- -----------------------
  Healthcheck runs in the Docker specification    Confirmed
  MinIO container                                 

  `createbuckets` alias   Compose container       Confirmed
  `harness` is not shared isolation               
  with MinIO                                      

  `mc ready local` is     Upstream source         Confirmed
  used in an upstream                             
  MinIO Compose sample                            

  Exact pinned server     Image inspection        Pending
  image includes `mc`     required                

  Exact pinned image has  Image                   Pending
  a usable `local` alias  inspection/runtime      
                          required                

  MinIO becomes healthy   Runtime required        Pending
  on a clean host                                 

  Bucket initialization   Runtime required        Pending
  completes after MinIO                           
  health                                          

  The app's S3 adapter    Harness drill required  Pending
  can PUT/GET/DELETE                              
  through MinIO                                   
  -----------------------------------------------------------------------

------------------------------------------------------------------------

## 3. Root-cause proof procedure --- exact pinned image

Do not test `minio/minio:latest`, `minio/mc:latest`, or a different
release. All commands below must use the exact image tag from the
repository.

### 3.1 Record image identity

Run from the repository root:

``` bash
docker pull quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z

docker image inspect \
  quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z \
  --format 'ID={{.Id}} DIGESTS={{json .RepoDigests}} ENTRYPOINT={{json .Config.Entrypoint}} CMD={{json .Config.Cmd}}'
```

Record the output in the HARN-09 evidence packet. The digest is
important because a tag is not, by itself, a cryptographic image
identity.

### 3.2 Prove executable availability

Inspect the image without starting the server:

``` bash
docker run --rm \
  --entrypoint /bin/sh \
  quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z \
  -c '
    set -eu
    echo "PATH=$PATH"
    command -v mc
    mc --version
  '
```

Expected outcomes:

-   **PASS:** `command -v mc` resolves an executable and `mc --version`
    exits 0.
-   **FAIL:** shell starts but `mc` cannot be found or cannot execute.
-   **INCONCLUSIVE:** the image has no `/bin/sh`. In that case inspect
    image metadata and test the healthcheck directly with Docker rather
    than assuming absence.

Do not interpret a failed `docker run --entrypoint /bin/sh` as proof
that `mc` is missing until the image's shell availability is
established.

### 3.3 Prove alias/configuration availability

If `mc` exists, inspect its configuration in the exact image:

``` bash
docker run --rm \
  --entrypoint /bin/sh \
  quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z \
  -c '
    set -eu
    mc alias list
    mc ready local
  '
```

Interpretation:

-   `mc alias list` must show a `local` target that is meaningful inside
    the MinIO container.
-   `mc ready local` must return exit code 0 when a server is running
    and ready.
-   If the alias exists but points to an incorrect endpoint, that is a
    configuration defect.
-   If `mc` exists but `local` does not, the Compose healthcheck is
    invalid for this image's default configuration.
-   If both work only after manually creating an alias, the default
    healthcheck remains invalid unless the image's normal startup path
    creates that alias before the first healthcheck.

The command above runs without a MinIO server, so `mc ready local` may
fail because the endpoint is unavailable. That result alone does **not**
distinguish "alias absent" from "server not started." Use
`mc alias list` to inspect alias configuration separately, then perform
the live test below.

### 3.4 Prove healthcheck behavior with the actual Compose project

First validate Compose rendering:

``` bash
docker compose -f deploy/local-harness/docker-compose.yml config --quiet
```

Start only MinIO:

``` bash
docker compose -f deploy/local-harness/docker-compose.yml up -d minio
docker compose -f deploy/local-harness/docker-compose.yml ps
```

Inspect the healthcheck state and logs:

``` bash
docker inspect fontmarket-minio \
  --format '{{json .State.Health}}'

docker inspect fontmarket-minio \
  --format '{{range .State.Health.Log}}{{println .Start "exit=" .ExitCode .Output}}{{end}}'

docker compose -f deploy/local-harness/docker-compose.yml logs --no-color minio
```

A confirmed root cause requires a repeatable non-zero healthcheck exit
with output identifying the failure, such as `mc: not found`, missing
alias, invalid alias configuration, or an endpoint/readiness failure.

Do not label a temporary startup delay as a permanent defect. Allow the
configured retry window and distinguish server startup from a
command/configuration failure.

### 3.5 Prove the dependency chain

Only after the MinIO healthcheck is healthy:

``` bash
docker compose -f deploy/local-harness/docker-compose.yml up -d createbuckets

docker compose -f deploy/local-harness/docker-compose.yml ps -a

docker compose -f deploy/local-harness/docker-compose.yml logs --no-color createbuckets
```

Then verify the bucket using the dedicated `mc` client container (which
configures its own `harness` alias):

``` bash
docker compose -f deploy/local-harness/docker-compose.yml run --rm \
  --entrypoint /bin/sh createbuckets -c '
    set -eu
    mc alias set harness http://minio:9000 \
      "$FONTMARKET_HARNESS_MINIO_USER" \
      "$FONTMARKET_HARNESS_MINIO_PASSWORD"
    mc ls harness/
    mc stat harness/fontmarket-harness
  '
```

If the one-shot service has already completed, `docker compose run`
creates a fresh client container and is useful for an independent bucket
verification. Do not assume that the alias from a prior one-shot
container persists into a new container.

Finally, run the app-level drill only with the documented local
environment and after all three services report healthy:

``` bash
php spark harness:drill minio
```

The drill's output must show storage, scanner, and mail PASS. CI unit
tests or command tests with fake transports are not substitutes for this
local protocol evidence.

------------------------------------------------------------------------

## 4. Test-first remediation strategy

### 4.1 Non-negotiable rule

**Write the failing regression test before changing Compose.** The test
must target the exact pinned image and verify the same healthcheck
command that Compose will execute. Do not "fix" this by changing the
image tag, removing the healthcheck, weakening the readiness condition,
or making `createbuckets` start before MinIO is ready.

### 4.2 Test matrix

  -----------------------------------------------------------------------
  Test ID                 Scenario                Expected
  ----------------------- ----------------------- -----------------------
  H09-T01                 Pull exact pinned MinIO Image resolves; digest
                          image                   recorded

  H09-T02                 `mc` executable lookup  Executable exists, or
                          in server image         test establishes it
                                                  does not

  H09-T03                 `local` alias           Alias exists and points
                          inspection              to intended local
                                                  server endpoint, or
                                                  failure is recorded

  H09-T04                 Start MinIO and run     Exit 0 once MinIO is
                          exact health command    ready

  H09-T05                 Fresh Compose project,  `minio` transitions to
                          MinIO starts            healthy within bounded
                                                  retry window

  H09-T06                 `createbuckets`         Does not run before
                          dependency              MinIO healthy

  H09-T07                 Bucket initialization   `fontmarket-harness`
                                                  exists and anonymous
                                                  access is disabled

  H09-T08                 Restart MinIO with      Service recovers
                          persistent volume       healthy; bucket remains
                                                  present

  H09-T09                 Full local harness      S3 PUT/GET/DELETE,
                                                  EICAR/clean ClamAV, and
                                                  SMTP probe all pass

  H09-T10                 Deliberately invalid    MinIO becomes unhealthy
                          healthcheck command in  and `createbuckets`
                          a disposable test       remains blocked
                          override                
  -----------------------------------------------------------------------

### 4.3 Suggested automated integration test

Add a small shell test under the repository's existing integration-test
convention (confirm the convention before choosing the final path), for
example:

`tests/integration/harness/minio-image-healthcheck.sh`

The script should fail fast and must not mutate application source or
HARN-01--08 tests.

``` bash
#!/usr/bin/env bash
set -Eeuo pipefail

COMPOSE_FILE="deploy/local-harness/docker-compose.yml"
IMAGE="quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z"
SERVICE="minio"
CONTAINER="fontmarket-minio"

cleanup() {
  docker compose -f "$COMPOSE_FILE" down --remove-orphans
}
trap cleanup EXIT

docker pull "$IMAGE"

docker image inspect "$IMAGE" \
  --format 'ID={{.Id}} DIGESTS={{json .RepoDigests}}'

docker compose -f "$COMPOSE_FILE" config --quiet
docker compose -f "$COMPOSE_FILE" up -d "$SERVICE"

# Wait for the actual container health state; never infer readiness
# merely from "running".
deadline=$((SECONDS + 180))
while (( SECONDS < deadline )); do
  status="$(docker inspect "$CONTAINER" \
    --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}no-healthcheck{{end}}')"

  case "$status" in
    healthy)
      break
      ;;
    unhealthy|no-healthcheck)
      docker inspect "$CONTAINER" --format '{{json .State.Health}}'
      exit 1
      ;;
  esac

  sleep 3
done

status="$(docker inspect "$CONTAINER" \
  --format '{{.State.Health.Status}}')"

if [[ "$status" != "healthy" ]]; then
  docker inspect "$CONTAINER" --format '{{json .State.Health}}'
  echo "MinIO did not become healthy before deadline" >&2
  exit 1
fi

# The dependency must now be eligible to start.
docker compose -f "$COMPOSE_FILE" up -d createbuckets
docker compose -f "$COMPOSE_FILE" ps -a
docker compose -f "$COMPOSE_FILE" logs --no-color createbuckets
```

This is a **test scaffold**, not a claim that the test has been
executed. Before committing it, adapt it to the repository's actual test
conventions, ensure the test project is isolated from a developer's
active harness, and make cleanup safe. In particular, do not run
`down -v` against a developer-owned project or persistent data volume.

### 4.4 Test assertions that must be added

The shell scaffold above must be extended with explicit assertions:

1.  The exact server image digest is recorded.
2.  The healthcheck's actual `Test` array from `docker inspect` matches
    the intended command.
3.  The health state becomes `healthy`.
4.  `createbuckets` exits with code 0.
5.  `mc ls harness/` returns the expected bucket.
6.  `mc anonymous get harness/fontmarket-harness` confirms no anonymous
    read/list policy.
7.  A restart preserves the bucket.
8.  A negative healthcheck override prevents the dependent initializer
    from running.

Use a dedicated Compose project name for CI, for example:

``` bash
PROJECT="fontmarket-harn09-${GITHUB_RUN_ID:-local}"
docker compose -p "$PROJECT" -f "$COMPOSE_FILE" up -d minio
```

Use the same `-p "$PROJECT"` on every command and cleanup call. For CI,
use an ephemeral runner and a unique project name. Prefer a separate
temporary volume/project over touching the developer's normal
`fontmarket-local-harness` volumes.

------------------------------------------------------------------------

## 5. Remediation decision tree

Do not choose a remediation until H09-T02 through H09-T04 have results.

### Case A --- `mc` is missing from the pinned MinIO server image

**Root cause:** the healthcheck invokes a client executable not present
in the server image.

Preferred remediation: use a healthcheck executable that is actually
present in the exact image and probes MinIO's own readiness endpoint.
MinIO exposes health endpoints under `/minio/health`; verify the exact
endpoint and executable availability against the pinned release before
adopting it.

Example only, **not yet approved**:

``` yaml
healthcheck:
  test:
    - CMD
    - curl
    - -fsS
    - http://127.0.0.1:9000/minio/health/ready
  interval: 10s
  timeout: 5s
  retries: 12
  start_period: 20s
```

Do not copy this snippet until `curl` is proven to exist in the exact
image and the endpoint returns the expected readiness status for that
release. If the image lacks a suitable HTTP client, use a minimal
purpose-built healthcheck binary/image strategy that is explicitly
tested; do not silently add an unpinned package installation at
container startup.

### Case B --- `mc` exists but `local` alias is absent or wrong

**Root cause:** the healthcheck relies on client configuration that is
not established in the server container.

Possible remediation options:

-   use a direct loopback readiness probe with an executable verified in
    the image; or
-   explicitly configure a local alias in the MinIO container's startup
    path, if this is supported and does not alter the server's
    entrypoint semantics.

Prefer the direct readiness probe because it avoids coupling server
health to a client configuration file. Do not rely on the `harness`
alias created by `createbuckets`; that alias belongs to a different
container.

### Case C --- `mc ready local` works in the exact image and Compose runtime

**Root cause:** the suspected HARN-09 issue is disproven.

Do not change the healthcheck. Close HARN-09 as **NOT A DEFECT /
VERIFIED** with:

-   exact image digest;
-   executable and alias inspection output;
-   `docker inspect` health log showing exit 0;
-   `createbuckets` completion evidence;
-   bucket and anonymous-policy verification;
-   restart/persistence result.

The remaining work is to add a regression test so a future image update
cannot silently invalidate the assumption.

### Case D --- healthcheck works, but bucket initializer still fails

This is a separate initializer/configuration finding, not a healthcheck
finding. Inspect:

-   `depends_on` condition and Compose version;
-   `createbuckets` entrypoint/argument expansion;
-   credentials expansion (`$$` versus `$`);
-   network DNS name `minio`;
-   MinIO API readiness versus cluster readiness;
-   bucket creation idempotency;
-   anonymous policy command exit code.

Do not fold unrelated failures into HARN-09 without separate evidence
and a distinct finding ID.

------------------------------------------------------------------------

## 6. Recommended Compose hardening (only after tests establish the chosen path)

Regardless of which healthcheck implementation is selected, preserve the
following invariants:

``` yaml
services:
  minio:
    # Keep the currently pinned image until a separate image decision.
    image: quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z
    healthcheck:
      # Must be executable in THIS container.
      # Must test the readiness condition required by createbuckets.
      # Must return non-zero on connection failure / not-ready.
      test: ["CMD", "...verified executable...", "...verified arguments..."]
      interval: 10s
      timeout: 5s
      retries: 12
      start_period: 20s

  createbuckets:
    image: quay.io/minio/mc:RELEASE.2025-08-13T08-35-41Z
    depends_on:
      minio:
        condition: service_healthy
```

Do not weaken `service_healthy` to short-form `depends_on: [minio]`;
short-form ordering does not prove readiness. Do not use `|| true`,
`exit 0`, or a check that only tests whether the process exists.

Also consider pinning image digests (not only tags) in a separate
controlled change. Digest pinning should be accompanied by a documented
update procedure and architecture compatibility checks; it is not a
substitute for the HARN-09 healthcheck proof.

------------------------------------------------------------------------

## 7. Acceptance criteria

HARN-09 may be closed only when all applicable criteria pass:

-   [ ] Exact pinned MinIO image is pulled and its digest recorded.
-   [ ] Healthcheck executable availability is proven inside the MinIO
    container.
-   [ ] Any required alias/configuration is proven inside that same
    container.
-   [ ] The exact healthcheck command returns 0 against a ready MinIO
    instance.
-   [ ] MinIO reaches `healthy` in a clean, isolated Compose project.
-   [ ] `createbuckets` waits for MinIO health and exits successfully.
-   [ ] `fontmarket-harness` exists and anonymous access is disabled.
-   [ ] Restart with persistent volume preserves the bucket and health.
-   [ ] Negative control demonstrates that a failing healthcheck blocks
    the dependent initializer.
-   [ ] Full `php spark harness:drill minio` passes against real local
    services.
-   [ ] CI records the integration evidence or the owner attaches the
    evidence pack.
-   [ ] Audit conclusion accurately distinguishes mock-contract CI from
    local protocol execution.

**Closure status before execution: OPEN / UNCONFIRMED.** Do not mark
PASS based only on source inspection or the upstream Compose example.

------------------------------------------------------------------------

## 8. Explicit frozen scope --- HARN-01 through HARN-08

This audit is additive. It must not rewrite, refactor, or re-open
previously closed harness contracts.

Frozen components include:

-   HARN-01: generated storage probe key contract.
-   HARN-02: cleanup and verified absence behavior.
-   HARN-03: full-profile posture / honest partial verdict.
-   HARN-04: ClamAV stream-read failure handling.
-   HARN-05: pinned local service images and service healthcheck policy
    (except the isolated HARN-09 MinIO healthcheck investigation).
-   HARN-06: command verdict / factory test seam.
-   HARN-07: target isolation and no-factory-on-denial invariant.
-   HARN-08: shared canonical `S3Endpoint::parse()` contract.

Allowed changes are limited to: - the MinIO service healthcheck, **if
and only if** runtime proof confirms it is defective; - HARN-09-specific
integration test(s); - HARN-09 evidence and audit documentation; - the
relevant runbook lines describing the verified MinIO healthcheck.

Forbidden changes: - changing S3 endpoint parsing or adapter behavior; -
changing target-isolation logic; - changing drill verdict semantics or
exit codes; - changing probe key generation or cleanup; - changing
ClamAV scanner behavior; - changing MinIO image tag as a shortcut; -
changing credentials, bucket name, ports, path-style, or HTTP posture; -
removing `service_healthy` dependency gating.

Any proposed change outside this list requires a separate finding and
explicit approval.

------------------------------------------------------------------------

## 9. Suggested implementation workflow for the coding agent

1.  Read this plan and the current `docker-compose.yml`; do not assume
    the repository still matches the reviewed version.
2.  Record `git status --short` and current `HEAD`.
3.  Run H09-T01 to H09-T04 against the exact pinned image.
4.  Write the failing test that captures the observed defect. If the
    test passes, do not invent a fix; record HARN-09 as disproven and
    add a guard test if appropriate.
5.  If failing, implement the smallest Compose-only correction.
6.  Run the HARN-09 test first, then the local harness integration test.
7.  Run the existing CI suites to prove no regression:
    -   PHPUnit `Tests`;
    -   PHPUnit `Security`;
    -   PHPUnit `MysqlConcurrency`;
    -   migration inventory/pre/post and no-pending checks;
    -   Composer audit recording;
    -   frontend production build.
8.  Confirm the diff touches only HARN-09-allowed paths.
9.  Record exact command output, image digest, container health logs,
    bucket verification, and drill report.
10. Commit only after the acceptance criteria are met. Do not push or
    change HARN-01--08 without authorization.

### Required final report format

``` text
HARN-09 RESULT: VERIFIED / FIXED / NOT A DEFECT / STILL OPEN
Repository HEAD:
MinIO image tag:
MinIO image digest:
mc executable:
local alias:
healthcheck command:
healthcheck exit:
MinIO health transition:
createbuckets exit:
bucket verification:
anonymous access policy:
restart/persistence:
negative control:
full harness drill:
CI run:
Files changed:
HARN-01–08 unchanged: YES/NO
Remaining owner actions:
```

------------------------------------------------------------------------

## 10. Final audit position

The repository source proves a potentially fragile boundary: a
healthcheck command is executed inside the MinIO server container, while
the separately configured `harness` alias belongs to the MinIO Client
initializer container. It does **not** yet prove that the pinned server
image lacks `mc` or its own `local` alias. The upstream MinIO Compose
example using the same command is a reason to test the exact image
rather than make a speculative edit.

**Recommended next action:** execute the image-inspection and runtime
proof in Section 3. Only then choose Case A, B, C, or D. Keep production
readiness on HOLD until the local service evidence pack is complete.
