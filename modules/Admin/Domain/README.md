# Admin — Domain

The Admin module's domain is small and deliberately read-only: it owns the
platform audit trail (`audit_logs`) plus the admin umbrella read models.

## Aggregate

- **AuditLogEntry** (`Entities/AuditLogEntry.php`) — immutable value object
  for one append-only audit row: `occurredAt`, `actorId`, `actorGroups`,
  `action`, `targetType`, `targetId`, `contextJson` (already scrubbed and
  length-guarded by the writer), `correlationId`, `createdAt`. It has no
  identity lifecycle beyond insertion: no mutators, no update path.

## Repository contract

`Contracts/AuditLogRepositoryInterface.php`:

- `insert(AuditLogEntry)` — append only;
- `list(filters{action?, actorId?, targetType?, since?}, PageRequest)` —
  newest-first page for the audit viewer;
- `countByAction(DateTimeImmutable $since)` — per-action totals feeding the
  dashboard audit summary tile.

**Retention (PRD invariant 13, `AdminRules::RETENTION_NONE`):** the
contract intentionally exposes NO update/delete/prune methods. Rows are
immutable once written; adding mutation to this interface is a contract
violation, not an extension.

## Invariants

1. **Append-only** — no `updated_at` column, no mutation seam (invariant 13).
2. **Transactional write** — inserts go through the shared `db()` connection
   and join the caller's open transaction; failures propagate (they roll
   back WITH the business write — invariant 15 analogue). No exception
   swallowing anywhere on the write path.
3. **Scrubbed context** — key names matching `AdminRules::CONTEXT_SCRUB_PATTERN`
   are stripped before serialization; serialized context is truncated to
   `AdminRules::MAX_CONTEXT_BYTES`.
4. **Actor context** — the writer stamps `actor_id`, `actor_groups` (the
   role context for privilege-abuse audits) and `correlation_id` from the
   CURRENT `ActorContext`; guests get nulls.

## Where things are not

The audit WRITE implementation lives in `Infrastructure/Audit/DatabaseAuditWriter.php`
(it implements the kernel contract `Common\Contracts\AuditWriterInterface`,
ADR-0012); the umbrella dashboard / audit viewer / users monitor queries live
under `Application/Queries` and are plain projections (explicit column lists,
never `SELECT *`).

See `Config/AdminRules.php` for the policy constants and the module
`Config/Services.php` for wiring (including the kernel `auditWriter()`
rewiring note for the main agent).
