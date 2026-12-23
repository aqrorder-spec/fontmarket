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

Services (loopback-only ports):

| Service | Address | Notes |
|---|---|---|
| MinIO S3 API | `http://127.0.0.1:9100` | console UI on `:9101`; harness bucket `fontmarket-harness` auto-created |
| clamd | `127.0.0.1:3310` (TCP) | first start downloads the signature DB (~1 min) |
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
asset.s3.endpoint = 127.0.0.1:9100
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
php spark harness:drill
```

Each drill runs through the app's OWN adapter seams (the same code the
production flows run — not a parallel harness):

| Drill | What is proven | PASS when |
|---|---|---|
| `storage` | put + read-back + delete of a probe object through the SigV4 adapter against MinIO (`asset.storageAdapter=s3`) | the read-back bytes equal the put bytes (mismatch/refusal = FAIL) |
| `scanner` | the EICAR test bytes are REJECTED and clean probe bytes PASSED through clamd (`asset.scanner=clamd`) | both verdicts correct; clamd unreachable = FAIL (the fail-closed policy itself is under drill) |
| `mail` | a probe email accepted by the SMTP transport (Mailpit) | the transport accepts the send; open `http://127.0.0.1:8025` to eyeball the rendered message |

Exit semantics are fail-closed: any FAIL exits non-zero (SKIP = nothing
configured to drill — e.g. `asset.scanner` still `noop`, or an empty
`email.SMTPHost` — and never counts as success).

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

- the `spark harness:drill` output (all three drills);
- a screenshot/export of the Mailpit message that arrived;
- the MinIO object browser listing for the `harness/*` probe keys;
- `docker compose ps` output showing the three services healthy.

## 6. Teardown

```bash
docker compose -f deploy/local-harness/docker-compose.yml down -v
```
