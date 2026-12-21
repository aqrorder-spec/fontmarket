# Production Runbooks (Phase-6, PRD §19 deliverable)

Operational procedures for the FontMarket MVP. Every runbook uses only the
commands that ship with the repository (CI gate-verified); owner-side steps
are marked OWNER.

| Runbook | Scope |
|---|---|
| [DEPLOYMENT.md](DEPLOYMENT.md) | First deploy + every release: gate chain, posture acknowledgment, install verification |
| [BACKUP_RESTORE.md](BACKUP_RESTORE.md) | MySQL dump/restore + post-restore integrity gates (PRD §19 "backup restore test") |
| [SCHEDULER.md](SCHEDULER.md) | Cron wiring for the queue/retention/cleanup commands (email queue + scheduler deliverable) |
| [LOAD_TESTING.md](LOAD_TESTING.md) | k6 catalog scaffold: how to run, what to record, acceptance thresholds |
| [INCIDENT_RESPONSE.md](INCIDENT_RESPONSE.md) | Triage ladder: app down / payment anomaly / cache staleness / data integrity |
| [WAV-01-HANDOFF.md](WAV-01-HANDOFF.md) | Owner verification go-live packet: every owner-side evidence field in one checklist |

Shared conventions:

- `php spark migrations:gate inventory|pre|post` is the schema authority
  (ERN-3): inventory 31 files / 18 namespaces, post gate 64 tables /
  81 FK / 109 unique indexes on MySQL 8.4 at the time of writing (MKT
  coupon batch included). The
  printed counts are the expected values — any drift fails the gate.
- The ERN-6 posture guard fails closed under production until the S3/AV
  adapters land: set `FONTMARKET_ACK_UNSAFE_POSTURE=1` ONLY as a
  documented interim acknowledgment (ADR-0007 posture unchanged).
- The Phase-6 cache (ADR-0018) is inert until the Redis swap: with the file
  handler, flush = clear `writable/cache/` per host.
