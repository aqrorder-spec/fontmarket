# FontMarket — Harness Re-audit (HARN-07 verification)

**Date:** 2026-12-26 (Asia/Jakarta)  
**Repository:** `aqrorder-spec/fontmarket`  
**Branch:** `main`  
**Reviewed HEAD:** `5df0b054a735d8992d1cd5e0b8760532ba9a8543`  
**HARN-07 implementation:** `416dfdb4a3d8b5f62d214b9fda05f683fd158b38`  
**CI-feedback fix:** `cd42fa10147b2657dfbd9b987bf1c515f1af0fd4`  
**Implementation CI:** [51831115427](https://github.com/aqrorder-spec/fontmarket/actions/runs/51831115427) — SUCCESS  
**Latest docs CI:** [51832212735](https://github.com/aqrorder-spec/fontmarket/actions/runs/51832212735) — SUCCESS  
**Mode:** Read-only source, tests, runbook, ledger and CI audit. No repository changes.

## 1. Executive result

**HARN-07 is not fully closed. A new P1 regression/security finding, HARN-08, remains OPEN.** The target-isolation gate checks a parsed host/port but accepts a scheme-prefixed endpoint even though the S3 adapter treats the configured endpoint as a raw host string. The adapter then constructs a URL by prefixing its own scheme. This means the accepted test input `http://127.0.0.1:9100` does not represent the endpoint the adapter will actually use.

Do not use the HARN-07 closure statement as proof of target isolation until HARN-08 is fixed and regression-tested. The next production-readiness checkpoint remains HOLD. Separately, actual Compose/MinIO/ClamAV/Mailpit execution evidence is still owner-side and absent from the reviewed CI.

## 2. Repository and CI evidence

The current `main` tip is `5df0b054a735d8992d1cd5e0b8760532ba9a8543`. Compared with the previous audit baseline `c88d53a1fa1add916bd80f45d5e0adfdf21da308`, four commits were added: HARN-07 plan/audit, implementation, CI-feedback fix, and ledger/documentation closure.

The HARN-07 code CI run `51831115427` and latest docs-tip CI run `51832212735` both completed successfully.

The code CI log reports:
- PHPUnit Tests: 1,803 tests, 8,237 assertions, 35 skipped.
- Security suite: 260 tests, 834 assertions.
- MySQL concurrency suite: 35 tests, 2,262 assertions.
- Migration inventory/pre/post gates and migrate status.
- Composer audit: no security vulnerability advisories found.
- Vite production build completed successfully.
- Scale/measurement output includes synthetic ledger 1k/10k/100k, payout contention 5/20/50 workers, and 20-worker webhook replay. These are CI synthetic measurements, not production SLO certification.

The same CI logs include HARN-07 command-test output for accepted and denied target profiles. They do **not** run Docker Compose or connect to real MinIO, ClamAV, or Mailpit. The passing harness messages in CI are injected-test-double scenarios, not owner-side integration evidence.

## 3. HARN-07 source review

### Verified improvements

- `HarnessTargetSnapshot::fromEnvironment()` captures target facts before drill factory invocation.
- `HarnessTargetIsolation::gate()` checks S3 endpoint/bucket/addressing/scheme flags, ClamAV host/port, SMTP host/port, and CI environment.
- The command invokes the isolation gate before `$this->drillFactory ?? $this->defaultDrillFactory()`.
- Both default smoke and MinIO profile are covered.
- Tests include remote AWS/S3, remote clamd, remote SMTP, wrong bucket/ports, production and unset environment, and command-level factory-not-invoked denials.
- The CI-feedback fix uses `PREG_UNMATCHED_AS_NULL` for optional regex groups.
- No migration or schema file changed in this batch; PK/FK/property audit is N/A.

### HARN-08 — P1: scheme-prefixed endpoint passes isolation but is not the adapter's effective host

**Direct source evidence:**

1. `HarnessTargetIsolation::parseHostPort()` strips an optional `scheme://` prefix before checking host and port.
2. `HarnessTargetIsolationTest::testASchemePrefixedLocalEndpointIsJudgedOnTheHostAndPort()` explicitly asserts that `http://127.0.0.1:9100` passes.
3. `S3SigV4Adapter::fromEnvironment()` passes `asset.s3.endpoint` directly into the adapter as `endpointHost`; it does not remove a scheme.
4. `S3SigV4Adapter::hostHeader()` returns the configured endpoint host directly in path-style mode.
5. `S3SigV4Adapter::send()` constructs the URL as `$this->scheme() . '://' . $this->hostHeader() . $uri`.

For the currently accepted input `http://127.0.0.1:9100`, the adapter constructs a URL beginning:

```
http://http://127.0.0.1:9100/...
```

The URL parser sees the adapter's first `http://` as the scheme and the next `http` token as the host, rather than using `127.0.0.1` as the host. The gate and adapter therefore disagree about the effective target. This can cause a request to resolve against a non-loopback host (or fail at DNS), contrary to the invariant that no remote target may be touched. This is a target-isolation bypass, not merely a malformed-config cosmetic issue.

**Root cause:** the gate validates a normalized interpretation of the endpoint while the adapter consumes the raw string. Security validation must validate the exact value consumed by the transport.

**Required remediation:**
- Reject schemes, paths, query strings, fragments, userinfo, whitespace, and any non-canonical host:port syntax in `asset.s3.endpoint`.
- For this local harness contract, accept only the documented bare host:port values (or normalize once in a shared parser used by both the gate and adapter; do not let the gate and adapter parse differently).
- Remove/reverse the positive scheme-prefixed-local test; add negative lanes for `http://127.0.0.1:9100`, `https://127.0.0.1:9100`, `127.0.0.1:9100/path`, query/fragment and userinfo forms.
- Add a transport-construction contract test proving the exact effective URL host is loopback before any request can be sent.
- Keep the command-level invariant: on any invalid endpoint, exit 1 and the drill factory is never invoked.

**Acceptance:** no endpoint string other than the exact canonical local host:port form can pass; the actual S3 transport URL host must be 127.0.0.1/localhost/::1 and port 9100. The gate and adapter must share the same parsing/normalization contract.

## 4. Other observations

- `HarnessTargetSnapshot::raw()` currently matches the precedence in `AdapterSelection::raw()` (`$_ENV`, then `$_SERVER`, then process environment); no mismatch found there.
- ClamAV host/port effective defaults are consistent with `ClamdAssetScanner::fromEnvironment()`.
- SMTP's empty host is treated as no target/SKIP; a configured host requires loopback and port 1025. `Config\\Email` default SMTP port is 587, which is denied.
- CI environment unset is denied, consistent with the documented production default.
- The runbook uses a bare endpoint `127.0.0.1:9100`; therefore accepting scheme-prefixed endpoint syntax is unnecessary and contradicts the documented config contract.
- VLM/frontend-design/reference-image comparison is N/A for this backend/CLI/security batch. Scale measurements are present in CI but do not certify production SLOs.

## 5. Checkpoint decision

| Gate | State |
|---|---|
| HARN-01, 02, 04, 05, 06 | Agent-side code/test closure recorded; HARN-05 runtime still owner-side |
| HARN-03 | Partial semantics and MinIO posture gate verified |
| HARN-07 | Implemented and CI green, but closure is challenged by HARN-08 |
| HARN-08 | **OPEN — P1** |
| Real Compose/MinIO/ClamAV/Mailpit evidence pack | Owner-side pending |
| Real AWS S3 / production provider verification | Owner-side pending |
| MinIO stand-in post-EOL decision | Owner-side pending |
| FIN-CP02 F14, PD-02/03/04, PRODUCTION_GAPS_DEFERRED | Owner-side pending |

**Decision: HOLD.** Close HARN-08 with test-first remediation, then re-audit the exact transport target. Even after that, do not promote the next production-readiness checkpoint until the owner-side local harness evidence pack and the remaining external-provider/business decisions are recorded.

## 6. Audit boundary

Read-only audit only. No source, tests, migrations, CI workflow, or docs were modified. No commit or push was performed.
