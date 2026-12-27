# Plan — ASSET-S3 Batch P: S3-M15 durable cleanup end-to-end proof (the production capture -> the database ledger -> the retry processor)

**Date:** 2026-12-28 · **Batch:** ASSET-S3-P · **Checkpoint:** S3-M15 (the FINAL milestone) of `docs/audit/ASSET-S3/ASSET-S3-REAUDIT-REMEDIATION-M11-M15.md` (§8)
**Baseline:** the S3-M14 closure `40756ee` (CI 52168170946 + harn09 green)
**Addresses:** the re-audit's M15 finding — M10's local proof FORCED the delete failure on real HTTP but MANUALLY inserted the job into `FakeCleanupJobRepository`; the production capture point -> the DATABASE ledger -> the retry processor was never proven end-to-end. Plus §8.2's audit: `findDueBatch()` is a bare SELECT with NO claim/lease — two workers can process the same row destructively.

## 1. The design

**The end-to-end lane (§8.1's core):** the REAL machine (InitiateUploadSession -> CompleteUploadSession -> ProcessUploadSession) over the REAL SigV4 adapter + the REAL cURL transport + the local SigV4-verifying reference server, wired to the REAL `DatabaseAssetCleanupJobRepository` (the SQLite tests lane) — the forced server-side 500 on the post-promotion staging delete makes the PRODUCTION capture point (`ProcessUploadSession::deleteQuietly` -> `enqueueIfAbsent`) write the PENDING database row AUTOMATICALLY (no manual enqueue anywhere); the REAL retry processor then closes the row over the same real wire (the object is really gone). The processor rides the M12 reference-recheck wiring (the real fake-backed seams of the lane).

**The claim/lease (§8.2's finding — the concurrency fix):**
- `CleanupJobStatus::CLAIMED` joins the state machine (the VARCHAR(32) column absorbs it — zero schema paths, PK/FK audit N/A).
- `AssetCleanupJobRepositoryInterface::claim(int $jobId): ?AssetCleanupJob` — the ATOMIC single-row CAS: `UPDATE ... SET status='claimed', next_attempt_at = now + CLEANUP_LEASE_SECONDS WHERE id = ? AND ((status='pending' AND next_attempt_at <= now) OR (status='claimed' AND next_attempt_at <= now))` — a plain single-row UPDATE (row-lock atomic on MySQL 8.4, MariaDB, AND the SQLite tests lane — no vendor features, no SKIP LOCKED).
- `findDueBatch` selects the due candidates: pending-due OR claimed-with-EXPIRED-lease (a crashed worker's row recovers when the lease elapses; the re-claim wins by the same CAS).
- `ProcessCleanupJobs` claims each candidate BEFORE the delete: a lost race (null) is contended-and-skipped (the new summary lane); a won claim proceeds through the existing done/retry/dead machine. The claim never bumps attempts (the retry accounting is untouched).
- The lease: `AssetRules::CLEANUP_LEASE_SECONDS = 300` (NEEDS_REVIEW, PRD-silent).
- The FakeCleanupJobRepository mirrors the claim semantics for the unit lanes.

**The lanes (§8.1's table):** the e2e capture (row pending, automatic) + the full closure (row done, the object really gone over the wire); the backoff honored (the REAL repo's due-window — the fake models every pending as due, so the integration lane is the due-window's subject, exactly as M09 documented); the terminal dead after the configured limit (with elapsed-time simulation on the due stamp); the duplicate capture idempotent; the concurrent-workers lane (two processors over the same ledger: exactly one delete per row, no double-close — the CountingStorageAdapter's static taps are the observable); the expired-lease recovery; the claimed-invisible-until-expiry; the ledger-failure safe fallback (the quiet capture — the promotion stands, nothing deleted without durable intent); the audit redaction over the DB row; the bounded batch; the ready-reference alert (the alert-only reconciliation at the command level over the DB).

## 2. Surface

Domain: the enum case + the interface method + AssetRules' lease constant. Infrastructure: DatabaseAssetCleanupJobRepository's claim + the widened due-selection. Application: ProcessCleanupJobs' claim loop. Tests: the fake's claim mirror + the new integration file. Zero migrations (the VARCHAR(32) status absorbs CLAIMED); zero workflow changes; the frozen capture semantics untouched (the quiet capture stays quiet).

## 3. Boundaries

No production credentials (fake `fontmarket-proof-*` + the SQLite tests lane); the M09 machine (backoff caps, dead policy, redaction) semantics unchanged; HARN-01..08 untouched; PG-S3-02/06 unchanged (the real-bucket/MinIO drills stay owner-side); regression = the full suite + the S3 local proof lane.
