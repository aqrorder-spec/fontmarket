# ADR-0023 — Local antivirus scanning via ClamAV clamd INSTREAM

- **Status**: ACCEPTED (2026-12-22, session 15; owner decision
  "Antivirus: Local antivirus scanning… such as ClamAV if compatible
  with the existing infrastructure" confirmed as a project requirement)
- **Context**: STR-006 requires scanning before readiness; the seam
  (`AssetScannerInterface`) shipped with the honest `NoopAssetScanner`
  (dev/test only; production boot fail-closed behind
  `FONTMARKET_ACK_UNSAFE_POSTURE`). The owner now fixed the engine:
  local ClamAV.

## Decision

1. **Adapter**: `Modules\Asset\Infrastructure\Adapters\Scanning\ClamdAssetScanner`
   over the clamd daemon INSTREAM protocol — connect (TCP or unix
   socket), send `zINSTREAM\0`, stream the quarantined bytes as
   4-byte-big-endian length-prefixed chunks, terminate with a
   zero-length chunk, read the NUL-terminated verdict line.
2. **Verdict mapping**: `stream: OK` (exact match) is the ONLY clean
   verdict → `ScanVerdict::PASSED`; `stream: <signature> FOUND` →
   `ScanVerdict::REJECTED` with the signature name in findings (drives
   the existing `scanning -> rejected` machine edge — the version can
   never become ready, never publishable/downloadable).
3. **Fail-closed policy** (owner requirement, enforced by the adapter
   AND the pipeline): unreachable daemon, connect/read timeout,
   garbage/indeterminate reply, dropped connection, size-limit errors,
   unreadable staging bytes ⇒ `ScannerUnavailable` is thrown —
   scanning is NEVER silently skipped. `ProcessUploadSession`
   propagates the exception and the upload stays quarantined in the
   `scanning` stage: not ready, no passed scan row, promotion
   impossible (pipeline lane
   `UploadLifecycleWithFakesTest::testUnavailableScannerLeavesTheUploadQuarantinedNeverReady`).
   This is the defined security policy answer to "quarantine or reject
   when scanning cannot be completed" — quarantine (retryable when the
   engine returns).
4. **Scan status + audit**: every completed scan records the existing
   `asset_scan_results` row (scanner id `clamd`, verdict, findings,
   timestamp) — audit information rides the existing STR-006 record
   shape; findings text carries the signature name only.
5. **Configuration** (env; non-secret): `asset.clamd.host` +
   `asset.clamd.port` (TCP; default port 3310) or `asset.clamd.socket`
   (unix; default `/var/run/clamav/clamd.ctl`); host wins when both
   are set. `asset.clamd.timeoutSeconds` (default 30). Selection:
   `asset.scanner=noop|clamd` via `AdapterSelection` (same posture
   story as ADR-0022: env-selected clamd makes the production posture
   SAFE without the acknowledgment flag).
6. **Tests**: protocol-level mock — a standalone PHP fake clamd server
   speaking the REAL INSTREAM protocol (byte-exact streaming asserted;
   modes ok/infected/garbage/drop/hang + unreachable + missing-file
   lanes). Labeled mock: real-ClamAV verification (definitions
   freshness, daemon supervision, EICAR behavior) is owner-side.

## Consequences / risks

- Owner must provision + supervise the clamd daemon (fresh definitions
  are an operational property the app cannot verify).
- Big-file scans are synchronous in the MVP posture; the documented
  queue-worker seam (`ProcessUploadSession` docblock) remains the
  scaling answer — no code change needed to move it there.
