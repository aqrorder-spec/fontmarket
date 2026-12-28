# Batch Plan — AUDIT Waves C + D: External Platform / Operations / Storefront-Growth (the loop continuation)

**Date:** 2026-12-28 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** HARN-11-RESIDUAL-REMEDIATION-H11-T06.md §13.10 Waves C + D (the recommended execution sequence): Wave C = P1 external platform and operations (Integration Hub; Developer/Public API; Operations readiness, DLQ, scheduler, maintenance and runbooks; Notification/SMTP + Asset/Delivery live staging evidence owner-run only). Wave D = P1/P2 storefront and growth (Content/Blog; Automation DSL/default workflow catalog; deeper Catalog/Search/Engagement/Analytics event and page-level audits; Cart/Checkout/Order/License/Delivery full negative-path and concurrency matrix).
**Go signal:** the user's "lanjut wave C-D loop" this session — the same loop pattern as Wave B (discovery → plan → deliverable → master inventory append → ledgers → push → CI poll → closure).
**Baseline:** `e58ad96` (the Wave B evidence-closure HEAD). Baseline lanes all verified first-hand: CI 52308504751 + Docs Audit Sync 52308577217 SUCCESS @ `e58ad96`; the Wave B matrix dispatch 52307914192 @ `8a9f768` 3/3 jobs SUCCESS. Code tree unchanged since `e39cff6` (all pushes since are docs-only, proven by diff each time).

## 1. Batch nature

- **READ-ONLY discovery + audit + one in-batch documentation remediation** (the runbook count drift, §4). Zero implementation: every Wave C missing domain is owner-decision-gated; the Wave D "deeper audit" lanes are audit passes recorded as coverage snapshots with named gaps (the full per-branch audits stay per-module work items per the master inventory §Method).
- **Docs-only paths:** `docs/**` only (two new audit docs, one plan, the master inventory append, ledgers, and the two runbook count refreshes — runbooks are the named Wave C lane and the refresh is the honest remediation of the discovered drift). The ci.yml docs-only lane applies.
- **TDD RED/GREEN: N/A** (no code). Guard surfaces: EngagementAuditDocsConsistencyTest, the docs-audit-sync registries + self-test, ci-summary. New docs auto-map via the documentation-map catch-alls.
- **PK/FK audit:** zero migration paths → no PK/FK changes authored; posture re-verified unchanged (§5).

## 2. Method — per lane, the §13.5 read-only discovery discipline at `e58ad96`

Wave C: (1) Integration Hub keyword/vocabulary sweep + the webhook-verification primitive check; (2) Developer/Public API route-segment + api-key/quota sweep; (3) the Operations inventory — spark commands, scheduler entries, health/readiness, queue/DLQ, maintenance, metrics/alerting, runbooks (with the count-drift check against the gate's own printed numbers); (4) the Notification/SMTP + Asset/Delivery owner-run boundary confirmation.

Wave D: (1) Content/Blog content-level sweep; (2) Automation sweep + the event-substrate inventory (the trigger side that a future rule engine would ride); (3) the deeper-audit lanes as first-hand coverage snapshots — the Analytics event taxonomy (NAME_MAP + the direct-recorded seam list), the bounded-pagination discipline (PageRequest clamps), the cache-invalidation discipline (CacheNamespaces bump sites), and the negative-path/concurrency test-lane counts for Cart/Checkout/Order/License/Delivery — with the honest gap statements.

## 3. The in-batch remediation (runbook count drift)

`docs/runbooks/README.md` + `docs/runbooks/DEPLOYMENT.md` carried pre-ASSET-S3 gate numbers (31 files / 18 namespaces; 64 tables / 81 FK / 109 unique). First-hand current values extracted from the code-carrying CI log (run 52302164658 @ `e39cff6`, tests job 161751581312): **"Migration inventory: 48 file(s) across 19 namespace(s)" + "Schema: 75 table(s), 102 foreign key(s), 137 unique index(es)"** — refreshed in-batch with the supersede note preserved (the historical numbers named, never silently rewritten).

## 4. Acceptance criteria

1. Wave C: all four lanes evidenced (Integration Hub + Public API rows via the §13.10 template; the Operations inventory as a mapped primitives table + gaps; the owner-run boundary confirmed).
2. Wave D: both missing-domain rows evidenced; the two deeper-audit lanes recorded as first-hand coverage snapshots with named gaps and first-hand counts (no over-claim: the full matrices stay per-module work items).
3. The runbook drift remediated with the refresh basis recorded.
4. Master inventory §9 append-only block; PROGRESS/MEMORY/SDD rows; docs-only CI green; docs-audit-sync green.
5. Zero code/schema/workflow paths; PK/FK posture unchanged; no credentials; HARN-01..08 frozen; HARN-09 runtime stays OPEN.

## 5. Push plan

Single batch push at completion → poll the docs-only CI lane + docs-audit-sync → closure statement. (No schema-contract dispatch this batch: the Wave B dispatch 52307914192 @ `8a9f768` is 3/3 green and the migration set is unchanged since — recorded as the standing evidence.)
