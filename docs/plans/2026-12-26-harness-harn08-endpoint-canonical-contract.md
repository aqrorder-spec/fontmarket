# HARN-08 Remediation Plan — Canonical Bare `host[:port]` S3 Endpoint Contract (gate + adapter share one parser)

- **Date:** 2026-12-26 (Asia/Jakarta)
- **Source finding:** FIN-CP02-HARNESS-REAUDIT-2026-12-26-**v2** (HARN-08, P1) — the re-audit that challenged the HARN-07 closure; imported into `docs/audit/HARNESS/` at this batch's closure.
- **Baseline:** `5df0b05` / docs CI [51832212735](https://github.com/aqrorder-spec/fontmarket/actions/runs/51832212735) SUCCESS (implementation CI for HARN-07: [51831115427](https://github.com/aqrorder-spec/fontmarket/actions/runs/51831115427) SUCCESS)
- **Pipeline:** superpowers (spec → TDD plan → red/green via CI → closure ledger); audit-first, no source changes outside this batch.

## 1. Spec (the safety invariant)

**Invariant HARN-08-ENDPOINT-CANONICAL:** `asset.s3.endpoint` is consumed by the S3 transport as a RAW HOST STRING. The only accepted spelling is the **canonical bare form** — `host`, `host:port`, `[ipv6]`, `[ipv6]:port` — where the host charset is `[A-Za-z0-9._-]` (bracketed IPv6: hex/colon/dot) and the port is digits 1–65535. Anything else — scheme prefix (`http://`, `https://`, any `scheme://`), path, query, fragment, userinfo, ANY whitespace, empty host, empty/non-numeric/out-of-range port, unbracketed IPv6 — is rejected **fail-closed**:

- by the **adapter**: `S3SigV4Adapter` construction throws `StorageAdapterException` (no request can ever be sent — the adapter prefixes its OWN scheme and must never end up building `http://http://127.0.0.1:9100/...`, whose parsed host is literally `http`, not a loopback);
- by the **isolation gate**: `HarnessTargetIsolation` answers `TARGET_NOT_ISOLATED`, exit 1, drill factory never invoked (HARN-07 wiring unchanged).

**One parser, two consumers.** The gate and the adapter MUST share the exact same parsing/normalization contract (the HARN-08 root cause was "the gate validates a normalized interpretation of the endpoint while the adapter consumes the raw string"). Both call the same pure `S3Endpoint::parse()`; the gate never re-implements endpoint parsing. The empty string stays the adapter's "AWS `s3.<region>.amazonaws.com` default" posture (remote — the gate denies it as before; the adapter treats it as no override).

**Why strict rejection, not silent normalization:** the runbook §2 documents the bare form (`asset.s3.endpoint = 127.0.0.1:9100`), so accepting anything else was never part of the config contract; a security boundary fails closed on unexpected shapes rather than guessing what the operator meant; and normalization would re-create the exact gate/adapter divergence risk this finding closes.

## 2. REA (verified at baseline `5df0b05` — the five re-audit claims)

1. `HarnessTargetIsolation::parseHostPort()` strips an optional `scheme://` prefix and any path/query/whitespace BEFORE judging host/port (`app/Common/Harness/HarnessTargetIsolation.php:242-278`) — the gate judges a normalized interpretation.
2. `HarnessTargetIsolationTest::testASchemePrefixedLocalEndpointIsJudgedOnTheHostAndPort()` asserts `http://127.0.0.1:9100` PASSES the gate (`tests/.../HarnessTargetIsolationTest.php:84-90`) — the positive lane that must be reversed.
3. `S3SigV4Adapter::fromEnvironment()` passes the endpoint through `trim()` only, raw, into `endpointHost` (`S3SigV4Adapter.php:97`).
4. `S3SigV4Adapter::hostHeader()` returns `endpointHost` verbatim in path-style mode (`:369-376`).
5. `S3SigV4Adapter::send()` builds `scheme() . '://' . hostHeader() . $uri` (`:359`) — for the accepted input `http://127.0.0.1:9100` (useHttp) the effective URL is `http://http://127.0.0.1:9100/...`, whose URL-parsed host is `http`, NOT a loopback. Target-isolation bypass confirmed.

Construction sites (all canonical today — the strict constructor validation breaks no existing lane): `S3SigV4AdapterTest` setUp/missing-config/path-style lanes (`''`, `''`, `'s3.us-east-1.amazonaws.com'`), `UploadObjectHygieneTest` (`''`), and the production factory `Modules\Asset\Config\Services.php:262-263` → `fromEnvironment()`. The command wiring itself (`HarnessDrillCommand::run()` gate at line 115, factory at 123) is correct and unchanged.

## 3. Design

1. **New pure class** `modules/Asset/Infrastructure/Adapters/Storage/S3Endpoint.php` — `final class S3Endpoint::parse(string $endpoint): ?array{host: string, port: int|null}`. Lives in the S3 ADAPTER's namespace on purpose: the endpoint contract belongs to the transport that consumes it, and the gate must import the adapter's contract (not the reverse) — that direction is the HARN-08 lesson. Grammar: `bracketed := '[' [0-9A-Fa-f:.]+ ']'`; `host := [A-Za-z0-9._-]+`; `port := digits, 1..65535`; endpoint := `bracketed | host | bracketed ':' port | host ':' port`. No trim inside (both callers trim upstream); host is lowercased (hosts are case-insensitive). Everything else → `null`.
2. **Adapter fail-closed:** `S3SigV4Adapter::__construct()` validates `endpointHost !== '' ⇒ S3Endpoint::parse() !== null`, else throws the new `StorageAdapterException::endpointNotCanonical(...)` (dedicated factory: a malformed value is a different failure from missing mandatory values). Class docblock documents the canonical contract. Every URL/presign path (`send()`, `presign*`) is safe by construction thereafter.
3. **Gate delegates:** `HarnessTargetIsolation::storageTargetViolations()` calls `S3Endpoint::parse()` (the private tolerant `parseHostPort()` is DELETED); the unparseable violation message now names the canonical contract ("not a canonical bare host[:port] target — scheme/path/query/fragment/userinfo/whitespace are rejected; the S3 adapter consumes the endpoint as a raw host string"). Class docblock updated. `HarnessDrillCommand` wiring unchanged.

## 4. TDD plan (red → green, executed by CI — PHP unavailable in the sandbox)

**New `tests/unit/Modules/Asset/S3EndpointTest.php`** — the parser matrix:
- positive: `127.0.0.1:9100`; bare `localhost`; `localhost:9100`; `s3.us-east-1.amazonaws.com`; `LOCALHOST:9100` (host lowercased); `[::1]`; `[::1]:9100`; host charset members (`a-b_c.d9`).
- negative (all `null`): `''`; `http://127.0.0.1:9100`; `https://127.0.0.1:9100`; `ftp://x`; `127.0.0.1:9100/path`; `?query`; `#fragment`; `user:pass@127.0.0.1:9100`; `http://user:pass@127.0.0.1:9100`; leading/trailing/interior whitespace; `:9100` (empty host); `127.0.0.1:` (empty port); `:abc`; `:0`; `:65536`; unbracketed `::1`; unclosed `[::1`; `[::1]junk`; `host::1000`; `user@host`.

**Updated `tests/unit/Common/Harness/HarnessTargetIsolationTest.php`:**
- REVERSED lane: scheme-prefixed local endpoint (`http://` and `https://` forms) is DENIED — `TARGET_NOT_ISOLATED`, summary names the canonical contract (the old positive "tolerant parse" lane is removed).
- new non-canonical lane: path/query/fragment/userinfo/whitespace forms all denied.
- unchanged: loopback aliases (`localhost:9100`, `[::1]:9100` still pass — they ARE canonical), the scheme-prefixed REMOTE lane (still denied), and every HARN-07 lane.

**Updated `tests/unit/Modules/Asset/S3SigV4AdapterTest.php`** — the HARN-08 acceptance lanes:
- transport-construction contract: with endpoint `127.0.0.1:9100` + path-style + HTTP (the documented MinIO posture), `put()` sends the EXACT URL `http://127.0.0.1:9100/fontmarket-harness/assets/...` — asserted both as the raw string AND decomposed via `parse_url()` (scheme `http`, host `127.0.0.1`, port `9100`, path with bucket) — proving the effective transport target is the loopback before any request can be sent.
- construction fail-closed: `http://127.0.0.1:9100`, `https://127.0.0.1:9100`, userinfo and path/query forms throw `StorageAdapterException` at construction and the fake transport records ZERO requests.

**Updated `tests/unit/App/Commands/HarnessDrillCommandTest.php`:**
- new command-level lane: documented local targets + `asset.s3.endpoint=http://127.0.0.1:9100` → exit 1 for BOTH the `minio` profile and the default smoke run, injected drill factory NEVER invoked (the HARN-07 command invariant extended to the canonical-contract denial).

**Runbook** (`docs/runbooks/LOCAL-INTEGRATION-HARNESS.md` §2): one clarifying comment on the endpoint line — bare `host:port` only, scheme-prefixed forms are rejected fail-closed (gate + adapter).

**Frozen:** `HarnessDrillVerdictTest`, `HarnessDrillTest`, signer vector tests, `UploadObjectHygieneTest`, all non-Harness/non-S3-adapter lanes.

## 5. Gates

- CI: unit Tests / Security / MysqlConcurrency (zero skips) / migrations inventory-pre-post + `migrate --all` + `migrate:status` / composer audit / frontend build — all green on the batch commit.
- Acceptance (re-audit §3): no endpoint string other than the exact canonical local `host:port` passes; the transport URL host is provably `127.0.0.1:localhost/::1` + port `9100`; the gate and adapter share ONE parser; invalid endpoint ⇒ exit 1 + factory never invoked.
- The harness strings in CI remain command-test output over injected doubles — NOT real-service evidence (unchanged owner-side boundary).

## 6. Boundaries (explicitly out of this batch)

- Real docker compose / MinIO / ClamAV / Mailpit evidence pack → owner-side (checkpoint gate unchanged: HOLD).
- Real AWS S3 / production-provider verification, MinIO stand-in post-EOL decision, FIN-CP02 F14 / PD-02/03/04 / PRODUCTION_GAPS_DEFERRED → owner-side.
- Migration PK/FK/property audit: N/A — no migration or schema path changes (verified: this batch touches no `app/Database/Migrations/**`).
- Frontend-design / VLM / reference-image comparison: N/A — backend/CLI/adapter batch. Scale/measurement: N/A — no performance-path change.
