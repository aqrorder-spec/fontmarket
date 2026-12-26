# HARN-09 — MinIO Healthcheck Deep-Audit Proof Plan (test-first)

**Date:** 2026-12-26 (Asia/Jakarta)
**Batch:** HARN-09-DEEP-AUDIT
**Mandate:** [HARN-09-DEEP-AUDIT-TEST-FIRST-REMEDIATION.md](../audit/HARNESS/HARN-09-DEEP-AUDIT-TEST-FIRST-REMEDIATION.md) — uploaded deep-audit plan, filed verbatim; `deploy/local-harness/docker-compose.yml` MinIO healthcheck (`["CMD", "mc", "ready", "local"]`) is an UNCONFIRMED P1 candidate that must be runtime-proven against the EXACT pinned image before any Compose change.
**Baseline:** HEAD `39577c5` / CI run [51837388804](https://github.com/aqrorder-spec/fontmarket/actions/runs/51837388804) — SUCCESS.
**Frozen scope (the attachment's §8, binding):** HARN-01..HARN-08 contracts are frozen; allowed changes are limited to the MinIO healthcheck (only if runtime proof confirms a defect), HARN-09-specific integration tests, HARN-09 evidence/audit documentation, and the runbook lines describing the verified healthcheck. Forbidden: changing the image tag as a shortcut, credentials, bucket name, ports, posture, S3 endpoint parsing, drill verdict semantics, `service_healthy` gating.

## 1. What this batch must answer

The attachment prescribes a decision tree that requires **runtime proof on the exact pinned image** (`quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z`) before any remediation:

- Case A — `mc` missing from the image → replace the healthcheck with a verified executable.
- Case B — `mc` present but `local` alias absent/wrong → direct readiness probe or explicit alias.
- Case C — `mc ready local` works → **NOT A DEFECT**, add a guard test only.
- Case D — healthcheck works but the initializer fails → separate finding.

The attachment's own non-negotiable honesty rule: *"Do not mark PASS based only on source inspection or the upstream Compose example."* Every agent-side conclusion below is graded against that rule.

## 2. Verification executed (REA, first-hand)

The sandbox has no Docker runtime and no PHP lane — but network access to the registries is live, so the acquisition path itself was probed exactly as a Docker client would (anonymous pull token → manifest). Evidence recorded in HARNESS-AUDIT.md §11:

| Probe | Result |
|---|---|
| quay.io anonymous pull token for `minio/minio` | granted with `actions: []` — **pull denied** (2026-12-26) |
| quay.io anonymous pull token for `minio/mc` | granted with `actions: []` — **pull denied** |
| quay.io anonymous pull token for `minio/operator` (control) | `['pull']` — the token flow itself works; the denial is repo-specific, not a client artifact |
| quay.io anonymous pull token for `prometheus/prometheus` (control) | `['pull']` + manifest HTTP 200 |
| Docker Hub `minio/minio` repository / tag lookup | **404 object not found** (repository gone) |
| Docker Hub `minio/mc` repository lookup | **404** |
| `dl.min.io` server/client binary paths | **HTTP 410 Gone** |
| External corroboration | milvus issue [#53430](https://github.com/milvus-io/milvus/issues/53430) (quay.io 401/403 reports; "register red hat then login quay with red hat sso"); [madewithlove.com blog](https://madewithlove.com/blog/thanks-for-all-the-buckets) (Feb-2026 archival, Docker Hub removal, quay mirror requires login) |

**Consequence:** the prescribed runtime proof (H09-T01 pull → T02..T04 in-image execution) **cannot be executed by any anonymous actor** — locally, in CI, or anywhere — because the pinned images are no longer anonymously pullable. This is a NEW finding beyond the HARN-09 suspicion, filed as **HARN-10 (P1)**: the harness fails at image acquisition before any healthcheck can run. Per the attachment's §8 rule ("any proposed change outside this list requires a separate finding"), HARN-10 is filed separately in HARNESS-AUDIT.md §11 and the runbook documents the `docker login quay.io` prerequisite.

## 3. Static provenance chain (source-level, exact pinned tags — supporting evidence only)

While the image bytes cannot be fetched, the image's own build recipe and the client's source are public and versioned at the exact pins. Read first-hand from the upstream repos at the pinned tags:

1. **`Dockerfile.release` @ `RELEASE.2025-10-15T17-29-55Z`** (minio/minio, raw fetch): the build stage downloads BOTH `minio` and `mc` binaries (minisign-verified) and the runtime stage is `FROM registry.access.redhat.com/ubi9/ubi-micro:latest` with `COPY --from=build /go/bin/mc* /usr/bin/` (also `minio*` and `curl*`), `ENV MC_CONFIG_DIR=/tmp/.mc`, ENTRYPOINT `docker-entrypoint.sh` (a `#!/bin/sh` script — so `/bin/sh` exists in the image). **→ `mc` ships in the exact server image at `/usr/bin/mc`** (H09-T02 statically: executable present).
2. **`cmd/config-v10.go` @ mc `RELEASE.2025-08-13T08-35-41Z`** (source tarball): `loadDefaults()` — called by `newMcConfig()` on a fresh config — auto-registers the built-in alias **`local` → `http://localhost:9000`** (empty keys), plus `s3`/`gcs`/`play`. With the image's `MC_CONFIG_DIR=/tmp/.mc` a fresh container resolves `local` with zero operator setup (H09-T03 statically: alias exists by default).
3. **`cmd/ready-main.go` @ the same tag:** `mc ready <alias>` constructs an **anonymous madmin client** for the alias URL and polls the cluster-health endpoints; `Healthy → return nil` (exit 0), otherwise retries every 5s — bounded by the Compose healthcheck `timeout: 5s` (a killed probe = non-zero → fail-closed) with `retries: 12`/`interval: 10s` absorbing startup. In the container, `localhost:9000` IS the MinIO server (`--address :9000`).
4. **Upstream compose @ the pinned server tag** uses exactly `["CMD", "mc", "ready", "local"]` on the same quay.io image family — the pattern is intentional and image-supported.

**Static conclusion:** every link of the suspect healthcheck is present at the exact pinned versions — **Case C lean (NOT A DEFECT)** — but per the attachment's honesty rule this CANNOT close HARN-09; the runtime proof stays owner-side (it needs quay.io credentials).

## 4. Test-first deliverables (this batch)

No Compose change (Case C lean + frozen scope + "do not fix without runtime proof"). The tests land BEFORE any future Compose change could be considered, per the attachment §4:

1. **`.github/workflows/harness-harn09.yml`** — the HARN-09 CI lane (a separate workflow, the schema-contract-matrix precedent):
   - **Always-on compose-contract assertions** (execute green today): `docker compose config` renders; the rendered JSON asserts the exact healthcheck array `["CMD","mc","ready","local"]`, the `service_healthy` dependency gating, the exact pinned images (no `latest`), the frozen ClamAV/Mailpit surfaces, loopback-only port bindings, and the absence of weakened-gate patterns (`|| true`, `exit 0`) in any healthcheck — the §6 hardening invariants, guarded against drift.
   - **Registry-access probe (HARN-10 evidence recorder):** every run re-probes the anonymous quay.io pull grants for both pinned images and records the outcome to the log artifact; optional `QUAY_USERNAME`/`QUAY_TOKEN` repository secrets (never in source control) docker-login the runner instead.
   - **Live proof matrix (H09-T01..T08 + T10 negative control), via `scripts/harness/harn09-compose-proof.sh`:** executes **only** when pull access exists (anonymous or credentialed) — image pull + digest record, `mc` executable + built-in `local` alias inspection inside the exact image, healthy transition in an isolated project (`-p fontmarket-harn09-<run>`), the healthcheck's own exit-code log, `createbuckets` completion, bucket existence + `anonymous none` policy, restart persistence, and the negative control (a deliberately-invalid healthcheck override must keep the initializer blocked). While access is denied the step records a `::notice::` and is skipped — the repo's composer-audit RECORD-ONLY precedent applied to an external registry condition, explicitly NOT a healthcheck proof.
2. **Runbook §1:** the verified registry-access state + the `docker login quay.io` prerequisite for the owner-side evidence pack.
3. **Audit trail:** the attachment filed verbatim + HARNESS-AUDIT.md §11 (HARN-09 disposition + the new HARN-10 finding) + ledger rows.

## 5. Boundaries

- No Compose change, no image-tag change (forbidden as a shortcut), no frozen-surface change — the CI lane ASSERTS the frozen surfaces instead of touching them.
- HARN-09 disposition after this batch: **OPEN / UNCONFIRMED (agent-side), owner-blocked** — runtime proof requires quay.io credentials the agent must never hold; static chain recorded in §3.
- HARN-10 (P1) disposition: documented agent-side + CI evidence recorder + runbook prerequisite; the remediation decision (quay login vs stand-in migration) is the owner's — the runbook already scopes migration as an owner decision.
- Zero schema paths: no migration, PK/FK audit N/A; migrations:gate manifest + Schema Contract Matrix unchanged.
- Local PHP lane unavailable — CI is the sole executor (plan §6 convention).

## 6. CI feedback loop

Commit 1 (audit record + plan + attachment import) → commit 2 (CI lane + script + runbook) → push → both workflows (`CI` + `Harness HARN-09`) must be GREEN on the push; the HARN-09 lane's own output must show: contract assertions PASS, registry probe DENIED (recorded), live matrix SKIPPED-with-notice. Any failure → CI-feedback fix commit → re-verify. Closure ledger (HARNESS-AUDIT.md §11 + PROGRESS/MEMORY/SDD_LEDGER) lands only after green.

## 7. Acceptance criteria mapping (the attachment §7)

- Exact pinned image pulled + digest recorded → **owner-side** (quay login) / auto via CI the moment access exists (the lane is wired).
- Healthcheck executable + alias proven in-image → static (§3) now; runtime owner-side.
- Compose renders, healthy transition, `createbuckets` waits+succeeds, bucket + anonymous policy, restart persistence, negative control → the dormant-but-ready live matrix.
- Full `php spark harness:drill minio` → stays owner-side (the drill needs the app + DB posture; recorded in the runbook §5).
- CI records the integration evidence or the owner attaches the pack → CI records the registry state every run; the healthcheck runtime evidence remains owner-side until credentials exist.
- Audit conclusion distinguishes mock-contract CI from local protocol execution → maintained verbatim (HOLD unchanged).
