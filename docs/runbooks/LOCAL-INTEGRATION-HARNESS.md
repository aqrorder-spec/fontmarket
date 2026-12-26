# Local-Integration Harness Runbook — MinIO / ClamAV / Mailpit (wave 4)

> Drill infrastructure for the owner-side integration halves of the
> EXTERNAL-INTEGRATION-PLAN (S3/ADR-0022, ClamAV/ADR-0023, SMTP mail).
> The harness stands up LOCAL stand-ins (MinIO = S3-compatible storage,
> clamd = real ClamAV, Mailpit = SMTP catch-all) so the app's OWN adapter
> code can be drilled end-to-end before real providers are wired.
> Evidence tier: LOCAL-HARNESS — real protocol traffic against local
> services; distinct from MOCK-CONTRACT (scripted fakes in CI), and never
> a substitute for the OWNER-SANDBOX/OWNER-PRODUCTION steps on the real
> providers (those stay as recorded in the external plan).

## 1. Start the harness

```bash
docker compose -f deploy/local-harness/docker-compose.yml up -d
docker compose -f deploy/local-harness/docker-compose.yml ps
```

Every service image is PINNED to a verified tag (HARN-05) and every
long-running service carries an explicit image-native healthcheck —
wait until `docker compose ps` shows `minio`, `clamav`, AND `mailpit`
as `(healthy)` before pointing the app at the harness. ClamAV's first
start downloads the signature DB (the 6m healthcheck start period
covers it; later starts are fast). Registry note: the MinIO community
project was archived upstream in Feb-2026 and its Docker Hub images
were removed — the compose file pins the FINAL community release
(`quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z`, quay.io is the
official remaining registry); migrating the local stand-in is an
owner decision, out of harness scope.

**2026-12-26 registry-access verification (HARN-09 deep audit / HARNESS-AUDIT.md §11):**
anonymous pulls of the two pinned MinIO images are now DENIED at quay.io (the
registry-auth grant for `minio/minio` and `minio/mc` comes back with an EMPTY
action set, while other public quay.io repos still grant anonymous `pull`;
Docker Hub's `minio/*` repositories are gone entirely and `dl.min.io` returns
HTTP 410). `docker compose up` therefore fails at image acquisition until the
operator first runs `docker login quay.io` with a free Red Hat account (upstream
context: milvus issue [#53430](https://github.com/milvus-io/milvus/issues/53430))
— or authorizes the stand-in migration (an owner decision). The MinIO
healthcheck itself (`mc ready local`) is statically verified against the exact
pinned sources — the server image ships `mc` (`Dockerfile.release` at the pinned
tag copies `/go/bin/mc*` to `/usr/bin/`), and mc's fresh config auto-registers
the built-in `local` alias to `http://localhost:9000` (the server's own
`--address :9000`); its runtime proof stays in the owner-side evidence pack
(§5), which now also requires the quay login. The CI lane
`.github/workflows/harness-harn09.yml` records the registry-access state on
every run and executes the full live proof matrix automatically once pull
access exists (optional `QUAY_USERNAME`/`QUAY_TOKEN` repository secrets —
never credentials in source control, PRD §13.1).

Services (loopback-only ports):

| Service | Address | Notes |
|---|---|---|
| MinIO S3 API | `http://127.0.0.1:9100` | console UI on `:9101`; harness bucket `fontmarket-harness` auto-created |
| clamd | `127.0.0.1:3310` (TCP) | first start downloads the signature DB (up to ~6m — `start_period: 6m`); the healthcheck pings the daemon via `clamdcheck.sh` |
| Mailpit SMTP | `127.0.0.1:1025` | catch-all, no relay; web UI on `:8025` |

Local-only credentials default to `fontmarket-harness` /
`fontmarket-harness-secret` (overridable via
`FONTMARKET_HARNESS_MINIO_USER`/`FONTMARKET_HARNESS_MINIO_PASSWORD` in
your shell). These are throwaway drill credentials — production
credentials live only in the deployment secret store (PRD §13.1).

## 2. Point the app at the harness (.env)

Append/override (these are the keys the CODE actually reads —
ADR-0022/0023; the stale `storage.*` names predate those ADRs):

```ini
# S3-compatible storage (MinIO) — ADR-0022
asset.storageAdapter = s3
asset.s3.endpoint = 127.0.0.1:9100    # BARE host:port ONLY — scheme/path/query/userinfo forms are rejected fail-closed (the adapter + the HARN-07/08 isolation gate share the S3Endpoint canonical contract)
asset.s3.region = us-east-1
asset.s3.bucket = fontmarket-harness
asset.s3.accessKeyId = fontmarket-harness
asset.s3.secretAccessKey = fontmarket-harness-secret
asset.s3.pathStyle = true
asset.s3.useHttp = true          # MinIO over plain HTTP — LOCAL HARNESS ONLY

# ClamAV clamd — ADR-0023
asset.scanner = clamd
asset.clamd.host = 127.0.0.1
asset.clamd.port = 3310
asset.clamd.timeoutSeconds = 30

# SMTP (Mailpit) — catch-all, nothing relayed
email.fromEmail = 'no-reply@fontmarket.invalid'
email.fromName = 'FontMarket'
email.SMTPHost = 127.0.0.1
email.SMTPPort = 1025
email.SMTPUser =
email.SMTPPass =
```

## 3. Run the drills

```bash
php spark harness:drill         # the smoke run over the CONFIGURED posture
php spark harness:drill minio   # the full MinIO/ClamAV/Mailpit integration profile
```

The smoke run drills whatever the environment actually configured and
reports honestly: a SKIP ("nothing configured to drill" — e.g.
`asset.scanner` still `noop`, or an empty `email.SMTPHost`) exits 0 but
the summary is labeled PARTIAL — a SKIP never masquerades as the full
posture. The `minio` invocation is the full-posture GATE: it
fail-fasts with `NOT_CONFIGURED` (exit 1, no drills executed) unless
the s3 + clamd + SMTP posture from §2 is active — under it all three
drills run and only then may the run claim PASSED.

Each drill runs through the app's OWN adapter seams (the same code the
production flows run — not a parallel harness):

| Drill | What is proven | PASS when |
|---|---|---|
| `storage` | put + read-back + delete + VERIFIED ABSENCE of a probe object through the SigV4 adapter against MinIO (`asset.storageAdapter=s3`) | the read-back bytes equal the put bytes AND the probe is verified absent after delete (mismatch/refusal/unverified cleanup = FAIL) |
| `scanner` | the EICAR test bytes are REJECTED and clean probe bytes PASSED through clamd (`asset.scanner=clamd`) | both verdicts correct; clamd unreachable = FAIL (the fail-closed policy itself is under drill) |
| `mail` | a probe email accepted by the SMTP transport (Mailpit) | the transport accepts the send; open `http://127.0.0.1:8025` to eyeball the rendered message |

Exit contract (fail-closed): **0** = no drill failed (PASSED all-green,
or PARTIAL with skips — the summary distinguishes them); **1** = any
drill FAILED, the requested profile is NOT_CONFIGURED, or the
configured targets are not the isolated local harness targets.

Target isolation (HARN-07, 2026-12-26 re-audit): before ANY drill
executes — for BOTH invocations — the command fail-closes
(`TARGET_NOT_ISOLATED`, exit 1, the drill factory is never invoked)
unless every configured target is the documented local harness target
from §1/§2: the MinIO endpoint must be a loopback host on port 9100
with `asset.s3.pathStyle=true`, `asset.s3.useHttp=true`, and the exact
harness bucket `fontmarket-harness` (an EMPTY `asset.s3.endpoint` is
the SigV4 adapter's AWS `s3.<region>.amazonaws.com` default — a remote
target, denied); clamd must be the TCP target `127.0.0.1:3310` (an
unset port resolves to the scanner's own 3310 default and passes; the
unix-socket mode is a different, undocumented target — denied); the
mail relay must be the Mailpit `127.0.0.1:1025` (an unset
`email.SMTPPort` resolves to the app default 587 — a production relay
posture — denied; an empty `email.SMTPHost` stays a SKIP, no target).
`CI_ENVIRONMENT=production` is rejected outright, and so is an UNSET
`CI_ENVIRONMENT` (CodeIgniter boots production by default). The local
harness never touches a remote or production target, and there is no
acknowledgment bypass: real-provider smoke testing is a separate,
explicitly authorized surface, never this command.

## 4. Optional deeper drills (the external plan's owner steps, against local stand-ins)

- **Presigned delivery**: after a purchase flow under the harness, verify
  the presigned GET URL fetches the master file from MinIO within the TTL
  (grant TTL now follows `Marketplace.downloadUrlTtlSeconds` — SET-001).
- **Scanner outage drill**: `docker stop fontmarket-clamav` → upload →
  the upload must stay quarantined in `scanning` (fail-closed, nothing
  ready); restart clamd → re-process → ready (the EXTERNAL-INTEGRATION-
  PLAN clamd outage procedure, locally).
- **Wrong credentials drill**: flip `asset.s3.secretAccessKey` → the
  storage drill (and any upload) must fail-closed with the typed
  `StorageAdapterException` — never a silent local fallback.

## 5. Evidence to record (attach to CHECKPOINTS.md when the owner drills)

- the `spark harness:drill minio` output (all three drills; the gated
  full-posture invocation);
- a screenshot/export of the Mailpit message that arrived;
- the MinIO object browser listing for the `harness/*` probe keys;
- `docker compose ps` output showing the three services `(healthy)`
  (each has an explicit healthcheck — minio via `mc ready local`, clamav
  via `clamdcheck.sh`, mailpit via `/mailpit readyz`).

## 6. Teardown

```bash
docker compose -f deploy/local-harness/docker-compose.yml down -v
```
