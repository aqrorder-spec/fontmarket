# PM-AUD-02 — Per-Module Deep Audit: License / Delivery (the post-paid fulfillment pair)

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main` · **Audited HEAD:** `bacba97` (PM1-REM-01 closure; code tree identical to `ff45d93`, proven by diff)
**Work order:** the user's "lanjut" (2026-12-28) — the recorded remediation sequencing's next installment (PM-AUD-01 §5.2). Plan [docs/plans/2026-12-28-per-module-audit-02-license-delivery.md](../../plans/2026-12-28-per-module-audit-02-license-delivery.md).
**Mandate:** master inventory §2 rows 18 / 19 — the fulfillment pair whose "full-matrix audit" Wave D delivered only as a coverage snapshot (the standing per-module work item per the master inventory §Method). Wave D baseline re-verified first-hand this batch: License 79 / Delivery 49 test methods (unit+feature+integration).
**Code evidence floor:** CI 52324942374 @ `ff45d93` (Tests 2148/9739 + 42 env-gated skips, Security 260/834, MysqlConcurrency 42/2433, migrations:gate 3× PASSED). Batch-start continuation recovery: the PM1-REM-01 closure-note push `bacba97` pair verified first-hand at the prior session's close (CI 52328245743 + Docs Audit Sync 52328325062 SUCCESS).
**Method:** full recursive first-hand read of the two module trees at `bacba97` (License 43 files / Delivery 37): every route → validation → application command → domain invariant → repository SQL → migration → test mapping; the outbox-claim discipline read (the issuance race surface); the concurrency-suite membership re-verified (12 files — none License/Delivery); scheduler registrations verified in `app/Config/Tasks.php`. **Nature:** read-only audit + remediation planning; zero implementation; zero code/schema/workflow paths changed; PK/FK posture re-verified unchanged from the migration files (§4 per module).
**Verdict vocabulary:** VERIFIED (first-hand positive evidence) · FINDING (a defect/exposure with severity + remediation checkpoint) · EVIDENCE GAP (a claim that lacks its proving lane) · NOTE (bounded observation, no action required).

---

## Module 1 — License (master inventory row 18)

### 1.1 Inventory (first-hand)

| Surface | Evidence (file:line) |
|---|---|
| Routes (8, session filter) | modules/License/Config/Routes.php:19-49 — admin/licenses CRUD (index/create/store/edit/update/deactivate) + account/library (index/detail `(:num)`/receipt) |
| Validation | AdminTemplatesController (410) — the house pattern; LibraryController (212) — buyer account surface |
| Commands | CreateTemplate, UpdateTemplate, DeactivateTemplate (LIC-001), IssueEntitlementsForOrder (214, LIC-003 — the order.paid fulfillment machine), ChangeEntitlementStatus (LIC-005) |
| Queries | EntitlementQuery, LicenseOptionQuery, LicenseReceiptQuery |
| State machine | EntitlementStatus MAP: active↔revoked only (EntitlementStatus:35-39) — drift-locked by EntitlementStatusTest |
| Entities/VOs | Entitlement, LicenseSnapshot (fromOrderItem:76-106 — the LIC-002 basis), LicenseTemplate, UsageLimit; 4 typed exceptions |
| Repositories | EntitlementRepository (137), LicenseSnapshotRepository, LicenseTemplateRepository |
| Migrations | 0140 CreateLicenseTemplates + 0900 CreateLicenseSnapshotsEntitlements (§1.4) |
| Scheduler | none owned — issuance rides the outbox (`outbox:process` everyMinute, claim-with-lease) + manual `spark license:issue-entitlements {orderId}` (IssueEntitlementsCommand:34) |
| Tests | 79 methods: 4 unit files + 2 integration (EntitlementRepositoryTest, LicenseTemplatesMigrationTest) + 2 feature (LibraryAccessTest 8, LicenseTemplatesAdminAuthzTest) |

### 1.2 VERIFIED lanes (first-hand)

1. **Paid-only issuance gate (invariant 7):** IssueEntitlementsForOrder:72-84 — only `paid|fulfilled|completed` issue; refunded/partially_refunded/disputed NEVER (re-)issue — DEC-012's TBD policy is respected, never invented. Null-snapshot orders return 0 silently (post-commit replay safety).
2. **The issuance transaction is whole:** per item, license_snapshot insert + entitlement insert + LicenseEntitlementGranted outbox + audit row all inside ONE transBegin/transCommit (issue:96-164) — a grant never publishes when the insert rolls back (invariant 15).
3. **Per-item idempotency (invariant 6):** the findByOrderItemId pre-check skips issued items (issue:103-109) with the entitlements UNIQUE(order_item_id) constraint as the hard floor beneath; a fully-replayed order returns 0 and skips markFulfilled (issue:171-181).
4. **Fulfillment marking AFTER commit, failure-tolerant:** markFulfilled catches InvalidTransitionException ("already fulfilled" — logged, issuance stands) and every other seam failure (logged; the manual spark retry reconciles) — issuance is never unwound by a fulfillment-marking hiccup (issue:182-214).
5. **Snapshot discipline (invariant 11 + LIC-002):** LicenseSnapshot::fromOrderItem refuses items without a license_snapshot payload (typed skip + reconciliation log — issue:110-141); terms are the frozen verbatim JSON; snapshots have NO update path anywhere in the repository surface.
6. **Library buyer-scope (IDOR):** EntitlementQuery::findForBuyer(userId, id) — absent/not-owned renders 404 identically (LibraryController:74-89); ENTITLEMENTS_SELF_READ at the boundary; the receipt lane re-uses the same buyer-scoped read.
7. **Admin gates:** every template use case requires ADMIN_SETTINGS_MANAGE at the boundary (CreateTemplate:66 — the recorded binding, no dedicated license key in the matrix); LicenseTemplatesAdminAuthzTest locks the negative paths.
8. **Frozen-seam consumption:** the issuance reads the Order ONLY through OrderSnapshotQueryInterface/OrderStatusMutationInterface (the PRD §8.3 discipline; the FK reference is database-level only — the 0900 migration's own docblock).
9. **Outbox claim-with-lease (OUT-001 wave 3, re-verified):** the order.paid replay is single-winner per event — atomic claim + lease; crash recovery re-selects after the lease; a lost claim skips (OutboxProcessor:60-69).

### 1.3 FINDING — PM2-LIC-01 (P3): the issuance idempotency is check-then-insert per item; a racing duplicate rolls back the WHOLE batch

- **Evidence:** IssueEntitlementsForOrder:117-121 (the pre-check) then insertWithSnapshot (EntitlementRepository:54-89 — a plain insert, no duplicate-key arm). Two drivers can race the same order: the outbox replay and the manual `spark license:issue-entitlements` retry (the claim-with-lease protects event-vs-event ONLY — OutboxProcessor:60-69 — never event-vs-manual).
- **Exposure:** the loser's insert dies on entitlements UNIQUE(order_item_id) — with transException off (the production/child posture, the PM1-REM-01 lesson) the repository's own guard throws `RuntimeException('entitlements insert failed')` after the silent insertID-0; with transException on, the raw DatabaseException propagates. EITHER WAY the whole batch rolls back — the OTHER items' already-inserted entitlements, their outbox events and audit rows included — and the failure surfaces as a generic error to the outbox failure handler (retry-with-backoff converges on the next pass via the pre-check, so this is retry-converging, constraint-protected, never corruption and never a duplicate entitlement). The class docblock's "duplicate cases are normal, not errors" is realized only through the retry loop, not through a graceful in-run translation.
- **Severity rationale P3:** the post-paid fulfillment lane (money-adjacent: the buyer's paid-for library); bounded by the UNIQUE floor + the self-healing retry; the buyer-visible symptom is delayed entitlement availability until the retry lands (normally one outbox pass).
- **Remediation checkpoint (a separate code-carrying batch class, riding the PM1-REM-01 patterns):** translate the per-item duplicate (both CI4 shapes — the classifier arm AND the silent insertID-0 arm) into the SKIP semantics the pre-check already implements (continue with the remaining items; granted counts only fresh rows); add `LicenseIssuanceConcurrencyTest` (two parallel issue() calls on one paid order → exactly items-count entitlements, both runs return cleanly, no raw failure).

### 1.4 PK/FK posture (read-only, from the migration files)

license_templates (0140): PK id BIGINT UNSIGNED AI · UNIQUE name · UNIQUE slug · usage-limit columns nullable (DEC-013 TBD) · no FKs (the platform-owned root). license_snapshots (0900): PK id · UNIQUE order_item_id (one snapshot per item) · FKs order_item_id→order_items, license_option_id→product_license_options (NULLABLE), license_template_id→license_templates (NULLABLE). entitlements (0900): PK id · **UNIQUE order_item_id (the idempotency floor, invariant 6)** · KEY buyer_id / product_id / order_id / (asset_version_id,status) (the STR-008 lookup) · FKs buyer_id→users, order_id→orders, order_item_id→order_items, product_id→products, asset_version_id→asset_versions (NULLABLE — unpinned purchase), license_snapshot_id→license_snapshots · status VARCHAR default 'active'. down() drops entitlements before license_snapshots (FK order). **Zero migration paths changed this batch.**

### 1.5 Secondary findings (P4, the recorded hardening class)

- **PM2-LIC-02 (P4):** ChangeEntitlementStatus:78-101 — guard-then-UNCONDITIONAL-write (EntitlementRepository::updateStatus is a plain model->update with no `WHERE status = expectedFrom` predicate): two parallel active→revoked transitions both record their events/audit while the row reflects the last writer; no money on the row (the status gates downloads only) — the same class PM1-CHK-01 closed on Checkout's coupon writes (conditional predicate + verdict + typed failure on the raced arm).
- **PM2-LIC-03 (P4):** CreateTemplate:69-77 + UpdateTemplate — check-then-insert/update over name/slug (both carry DB UNIQUEs, 0140:110-111): a racing duplicate create dies raw on the UNIQUE instead of the typed TemplateNameTaken; admin-only surface (ADMIN_SETTINGS_MANAGE), fail-closed, single-actor class.

### 1.6 Module verdict

License = **PRESENT — CI EVIDENCE**; the fulfillment machine's positive architecture held end-to-end under the full read (paid-only gate, whole-batch transaction, idempotency floor, frozen-seam consumption, buyer-scoped library); one P3 finding (PM2-LIC-01 — the PM1-ORD-01 class on the fulfillment lane) + two P4 hardening notes. Master inventory row 18's audit half closes with this document.

---

## Module 2 — Delivery (master inventory row 19)

### 2.1 Inventory (first-hand)

| Surface | Evidence (file:line) |
|---|---|
| Routes (2, session filter + ratelimit) | modules/Delivery/Config/Routes.php:42-50 — POST account/downloads/(:num) (request, `ratelimit:20,60` per §14.1 sensitive actions) + GET (:num)/latest (proxied stream — entitlement-keyed, session-scoped, deliberately NOT grant-ref-keyed: invariant 8) |
| Validation | DownloadsController (218) — ActorContext snapshot in, TemporaryAccess/RedeemedDownload out |
| Commands | RequestDownload (322, STR-008/009 — the request pipeline), RedeemGrant (180, the per-request redemption), ExpireGrantsCommand (TTL sweep) |
| Queries | EntitlementAuthorizationQuery (the frozen Asset seam impl), DownloadGrantQuery, DeliveryStatsQuery, DatabaseProductTitleQuery |
| State machine | GrantStatus MAP: issued=>[redeemed,expired,revoked]; terminals empty (GrantStatus:36-43) — drift-locked by GrantStatusTest |
| Entities/VOs | DownloadGrant, DownloadEvent, DownloadFilenamePolicy (T-S3-027 header-safe by construction) |
| Repositories | DatabaseDownloadGrantRepository (markRedeemed/markExpired conditional writes), DatabaseDownloadEventRepository |
| Policy | SettingsBackedDeliveryPolicy (SET-001 live settings: downloadAttemptLimit 0=uncapped, downloadUrlTtlSeconds 30..3600) |
| Migrations | 1000 CreateDeliveryTables + 1225 RedactPresignedGrantUrls (DATA-ONLY, irreversible) (§2.4) |
| Scheduler | app/Config/Tasks.php:66 — `delivery:expire-grants` every 5 minutes |
| Tests | 49 methods: 5 unit + 1 integration + 3 feature (+3 Asset-side delivery lanes) |

### 2.2 VERIFIED lanes (first-hand)

1. **The request pipeline is the audited STR-008 machine (re-verified at this HEAD):** RequestDownload:92-215 — buyer-scoped entitlement read → denied-AND-RECORDED before every throw (no_entitlement / revoked / not_ready / limit_reached: the download_events row + the best-effort analytics note both precede the exception — STR-008 acceptance) → ready-asset resolution (version exists + isReady) → the frozen policy seam → grant insert + granted/expired events + TWO outbox events in ONE transaction (215-262).
2. **The presigned URL is a bearer credential handled as one (AST-DC-07, re-verified):** the URL rides TemporaryAccess in-process only; the grant row carries mode + expiry (RequestDownload:226-246 — `null` url column); the audit row and analytics payloads carry ids + reason only; object_key stays server-held; the 1225 migration redacted the historical rows DATA-ONLY with a documented no-op down() (an irreversible redaction — the exposure cannot be reconstructed from history).
3. **The redemption is the DEL-001 atomic conditional write:** RedeemGrant:113-131 — `markRedeemed` carries `WHERE status = 'issued'` + affected-rows verdict (DatabaseDownloadGrantRepository:80-91); exactly ONE of two parallel redeems lands; the loser re-reads canonical state and surfaces the typed failure. The lazy-expiry lane is the same conditional shape (markExpired:93-106, DEL-001 comment) — a redemption that landed first is never overwritten.
4. **Invariant 8 (knowing the ref is not enough):** RedeemGrant:90-100 — the buyer scope comes from the ActorContext; a foreign grant ref resolves the SAME GrantNotFound as an unknown ref (no existence oracle); the stream route is entitlement-keyed + session-scoped, never grant-ref-keyed (Routes docblock).
5. **The S3-M08 response-override discipline:** the presigned GET carries the attachment disposition + the SAFE policy filename + the validated MIME + the private cache posture as SIGNED query params (RequestDownload:172-187); the proxied fallback sets the same headers at the controller; the filename derives from trusted metadata only (DownloadFilenamePolicy — T-S3-027).
6. **Policy seams are LIVE (SET-001):** the attempt limit and URL TTL read the persisted Marketplace settings per evaluation (SettingsBackedDeliveryPolicy — a settings change takes effect without restart); unit lanes pin fixed-value doubles.
7. **Route-level rate limit on the grant-issuing POST:** `ratelimit:20,60` per entitlement path (§14.1) on top of the session filter.
8. **The expiry sweep is registered and bounded:** every 5 minutes (Tasks.php:66); listExpired bounded (default 100, max 1000); the sweep loop guarded by the conditional markExpired write.

### 2.3 FINDING — PM2-DEL-02 (P3, evidence gap): NO Delivery concurrency lane exists — the redeem CAS, the lazy-expiry race, and the attempt-limit count-then-grant are all unproven on the real DB

- **Evidence:** the mysql-concurrency suite is 12 files (9 financial/identity lanes + the 3 PM1-REM-01 creation lanes) — NONE Delivery. The strongest in-module concurrency discipline (the DEL-001 conditional writes) is therefore construction-argument-only on the real database.
- **The three unproven races:** (a) two parallel redeems of one grant → exactly one redemption (the DEL-001 claim); (b) a lazy expiry racing a redemption (markExpired vs markRedeemed on the same row); (c) the attempt-limit count-then-grant — EntitlementAuthorizationQuery:84-97 counts issued grants over a 24h window THEN the caller inserts the new grant: two parallel requests both count N < limit → both issue → the limit overshoots by the racing-writer count (an anti-abuse control, not money; bounded overshoot; no proving lane).
- **Remediation checkpoint (a separate code-carrying batch class):** `DeliveryRedeemConcurrencyTest` (two parallel redeems → exactly one redeemed, the loser typed-failed; a sweep racing a redemption → exactly one outcome) + optionally `DownloadLimitConcurrencyTest` for the count-then-grant overshoot (the remediation would be a bounded-tolerance decision — an owner call whether the anti-abuse limit needs exactness under races or a ±racing-writers tolerance is acceptable).

### 2.4 PK/FK posture (read-only, from the migration files)

download_grants (1000): PK id · UNIQUE grant_ref ('DG-'+OpaqueId — public opaque, ADR-0008) · KEY entitlement_id / buyer_id / asset_version_id · FKs entitlement_id→entitlements, buyer_id→users, asset_version_id→asset_versions (all explicit RESTRICT) · object_key VARCHAR(500) server-held · delivery_mode presigned|proxied · url VARCHAR(500) NULL (redacted since 1225) · status default 'issued' · attempts counter · expires_at TTL. download_events (1000): PK id · grant_id/entitlement_id/buyer_id/asset_version_id ALL NULLABLE (denied rows carry no grant) · result + reason + correlation_id (risk metadata). RedactPresignedGrantUrls (1225): **DATA-ONLY** — `UPDATE download_grants SET url = NULL WHERE url IS NOT NULL`; down() is a documented NO-OP (the redaction is one-way by design); the migration-gate table manifest and schema fingerprints untouched by construction. **Zero migration paths changed this batch.**

### 2.5 Secondary finding

- **PM2-DEL-01 (P4):** ExpireGrantsCommand:64-79 — the sweep appends the expired download_events row UNCONDITIONALLY per selected grant, ignoring markExpired's affected-rows verdict: a redemption that landed between the selection and the write leaves the row 'redeemed' while the event still records 'expired/ttl_swept' — a persisted audit-accuracy divergence (bounded: the row state itself is never wrong — the conditional write held; only the event log over-records). Remediation: check the verdict, append the event only on a true move (the PM1-REM-01 checkout-sweep child's exact discipline).

### 2.6 Module verdict

Delivery = **PRESENT — CI EVIDENCE**; the request/redemption pipeline's security posture held end-to-end under the full read (bearer-credential discipline, conditional CAS writes, invariant-8 scoping, live policy seams, rate limiting); one P3 evidence gap (PM2-DEL-02) + one P4 audit-accuracy note. Master inventory row 19's audit half closes with this document.

---

## 3. Cross-module conclusions (the pair as one fulfillment path)

1. **The fulfillment discipline holds end-to-end (first-hand):** order.paid → claim-with-lease replay → paid-only issuance gate → per-item idempotent snapshots+entitlements in ONE transaction → markFulfilled after commit → buyer-scoped library → STR-008 request pipeline → conditional-CAS redemption → TTL sweep. The browser never sees an object key, a presigned URL persists nowhere, and entitlements only ever follow a paid-ish order.
2. **The pair's defect class mirrors PM-AUD-01's, one lane later:** check-then-insert around UNIQUE anchors without the duplicate-key translation (PM2-LIC-01 on entitlements; PM2-LIC-03 on templates) + guard-then-unconditional-write status lanes (PM2-LIC-02) — the same classes PM1-REM-01 just closed on the creation lanes, now found on the fulfillment lanes. The PM1-REM-01 remediation patterns (the two-shape duplicate translation, the conditional predicate + verdict) transfer directly.
3. **Coverage asymmetry re-confirmed for the pair:** every money-POST-confirm financial lane carries real-DB concurrency evidence; the fulfillment pair (issuance, redemption, lazy expiry, attempt limit) carries NONE — PM2-DEL-02 + PM2-LIC-01's proving-lane halves record exactly that.
4. **Scheduler posture:** delivery:expire-grants every 5 min (registered); the License issuance rides the outbox everyMinute + the manual spark retry (the recorded trigger paths); the outbox claim-with-lease protects event-vs-event only — the manual-retry overlap is the issuance race surface.
5. **Decision register posture unchanged:** DEC-012 (refund-driven revocation policy TBD — the transitions exist parameterized, no automatic hook) and DEC-013 (usage-limit semantics TBD on the templates) stay TBD-marked in code; nothing was invented.

## 4. Remediation sequencing (recommended order, not owner approval)

1. **PM2-REM-01 (one code-carrying batch, TDD RED/GREEN, riding the PM1-REM-01 patterns):** PM2-LIC-01 (the issuance duplicate translation → skip-item semantics + LicenseIssuanceConcurrencyTest) + PM2-LIC-02 (the conditional status-change predicate + verdict) + PM2-DEL-01 (the sweep's verdict-checked event) + the Delivery concurrency lanes (redeem CAS + lazy-expiry race; the attempt-limit overshoot lane as the owner-tolerance decision). PM2-LIC-03 (template CRUD translation, admin surface) may ride the same batch or wait.
2. Then the series continues per the recorded sequencing: the deeper per-module rows (2/3/4/25) → Identity/Creator/Promotion/Admin/Notification (1/7/11/23/27) → Payment/Finance LAST (15/16).

## 5. Closure status

PM-AUD-02 = **AGENT-SIDE COMPLETE** for the pair's audit half. All findings are documentation; zero code/schema/workflow paths changed; HARN-01..08 frozen surfaces untouched; no credentials requested or used; HARN-09 runtime stays **OPEN / owner-blocked** (HARN-10 registry denial — unchanged); the owner decision register (DEC-012/013 + domain policies) still gates every implementation lane. Next batch options: PM2-REM-01 (the remediation batch above) or the per-module series' next rows — the owner chooses; both are agent-side executable.

---

## 6. Batch push evidence (the closure record, 2026-12-28 — first-hand)

The PM-AUD-02 batch push at `50c66d0` (one commit: plan + deliverable + master inventory §10.2 + PROGRESS/SDD/MEMORY rows): **CI run 52329720278 (push) SUCCESS** on the docs-only lane (the detector + summary green, the PHP matrix skipped by design — the code tree unchanged since `ff45d93`) + **Docs Audit Sync run 52329788088 (workflow_run) SUCCESS** — both verified first-hand this session. PK/FK posture: zero migration paths in the batch — the Wave B matrix dispatch 52307914192 stands as the schema evidence (the migration set unchanged since, proven by diff). This closure-note push's own lanes follow the standing pattern: verified at the next session's continuation recovery.

## 7. Remediation closure record (2026-12-28 — first-hand, PM2-REM-01)

The PM-AUD-02 findings' remediation batch closed at `add788b` (ten commits: RED fd91405 + RED fix-ups e578cc8 / 6e049e5 + GREEN 3775567 + CI-feedback r1 05aa561 / r2 264b795 / r3 49f6ffa / r4 36d4145 / r5 bb5874a / r6 add788b; plan docs/plans/2026-12-28-pm2-rem-01-fulfillment-lane-remediation.md): the RED state observed first-hand on the runner (run 52337767794 @ 6e049e5 — exactly the 11 intended failures, zero unintended), the final **CI 52358659589 (push) SUCCESS** with Run tests ✓, Security ✓, **MysqlConcurrency ✓ (14 files / 45 methods by grep — LicenseIssuance + DeliveryRedeem X1/X2 green on MySQL 8.4)**, composer audit exit 0, frontend build ✓, + Docs Audit Sync 52359592704 SUCCESS — the step verdicts read first-hand through the Actions jobs API; the runner's printed counts were not readable this session (anonymous API: job logs admin-only), so none are cited. **PM2-LIC-01 REMEDIATED + PROVEN (the real issuance race on MySQL 8.4); PM2-LIC-02 / PM2-LIC-03 REMEDIATED (SQLite-pinned); PM2-DEL-01 REMEDIATED + PINNED (X2); PM2-DEL-02's proving half CLOSED (X1 + X2) — its attempt-limit overshoot half stays an OWNER-tolerance decision, not closed.** One finding the audit did NOT list surfaced by the batch's own lane and is closed with it: **PM2-LIC-04 (P1, lane-discovered, r4 36d4145)** — `OrderSnapshotQuery`'s item map used the array union `$row + ['license_snapshot' => decode(…)]`, which never overrides the left key, so the real issuance path received raw JSON text and skipped EVERY item (a silent no-op: granted 0, no entitlements, no markFulfilled); fixed + pinned on the fast suite by `OrderSnapshotQueryDecodesItemPayloadsTest`. Full dispositions: master inventory §10.3. Zero migration paths (proven by diff fc312b7..add788b); HARN-01..08 frozen; no credentials; HARN-09 runtime stays OPEN/owner-blocked; DEC-012/013 remain TBD-marked.
