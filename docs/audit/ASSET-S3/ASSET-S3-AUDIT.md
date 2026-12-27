# ASSET-S3 DIRECT-MIGRATION AUDIT — Full Repository, Business-Flow, and Production-Readiness

**Audit ID:** ASSET-S3-AUDIT-2026-12-27
**Roles:** Principal Software Architect + Security Auditor + Lead QA Engineer
**Work order (verbatim, owner-supplied):** filed verbatim at `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (this batch).
**Audited baseline (work order):** `09ce5c8eed855b1abfc1ae087ae1528582077f2e`
**Audit HEAD:** `09ce5c8` — **IDENTICAL to the work-order baseline. Zero drift.**
**Working tree:** clean; branch `main`; origin `aqrorder-spec/fontmarket`.
**HEAD CI (first-hand, GitHub API this session):** CI run `51978051075` success + HARN-09 run `51978050996` success (both @ `09ce5c8`, 2026-12-26T16:50Z). Last recorded totals: Tests 1897 / 8700 assertions + 37 env-gated skips; Security 260/834; MysqlConcurrency 37/2292 zero skips; `migrations:gate` inventory/pre/post PASSED; composer audit 0; Vite OK.
**Boundary honored:** audit-only batch — ZERO source-code changes, ZERO schema paths (PK/FK audit recorded in §4), HARN-01..08 surfaces untouched, no production credentials requested or used, no production writes, no deployment.

---

## 0. Executive verdict

1. **All nine work-order findings (AST-S3-01..09) are CONFIRMED first-hand at HEAD.** The work order's audit baseline equals the current HEAD, so every claim revalidates with **no delta to document** (the reference-vs-latest comparison is the strongest possible outcome: `git rev-list --count 09ce5c8..HEAD` = 0).
2. **The current machine's correctness invariants are strong and must be frozen before implementation** (§3): CAS-fenced state machine, scan-before-ready, immutable ready keys, entitlement-before-signing, presigned-URL redaction, atomic grant redemption, PK/FK floors. The migration plan's S3-M01 (contract freeze) is well-aimed and its characterization scope is correctly identified.
3. **Business-flow verdict:** the upload → inspection → promotion → delivery → purge pipeline is internally consistent and auditable (§5); the gaps are exactly the nine findings — proxied upload, metadata-blind promotion, no cross-field visibility policy, unwired presign, full-body string I/O, best-effort cleanup, generic download naming, and no preview pipeline (the `public`/`derived` classes currently have **zero serving routes at all**).
4. **Production-readiness verdict:** agent-side CI is green at scale (1897 tests); every remaining release blocker is **owner-side** and is carried in the production-gap register (§7, all `PENDING_PRODUCTION_VERIFICATION`). Locally implementation-complete will never imply production-verified.
5. **Recommended next batch:** S3-M01 contract-freeze characterization lanes — plan ready at `docs/plans/2026-12-27-asset-s3-m01-contract-freeze.md`.

---

## 1. Repository state and zero-drift proof

| Check | Result |
| --- | --- |
| HEAD vs work-order baseline `09ce5c8` | `git rev-list --count 09ce5c8..HEAD` = **0**; `merge-base --is-ancestor` = true (HEAD **is** the baseline) |
| Working tree | clean (`git status --short` empty) |
| Branch / remote | `main` / `aqrorder-spec/fontmarket` |
| Inherited mandate status | HARN-07 (P1) CLOSED @ `cd42fa1` (CI 51831115427); HARN-08 (P1) CLOSED @ `c75706e` (CI 51836378349); HARN-09 runtime matrix OPEN/owner-blocked (HARN-10 registry gate) — see `docs/audit/HARNESS/HARNESS-AUDIT.md` §9/§10/§13 |
| Re-audit reports | IN REPO: `docs/audit/HARNESS/FIN-CP02-HARNESS-REAUDIT-2026-12-26.md` + `-v2.md` |
| Latest commits | `09ce5c8` (HARNESS Batch H closure) ← `e04fb86` ← `8003216` ← `1d769b1` ← `91b2748` (STOREFRONT F + HARNESS G) ← … 43 commits since FIN-CP02 baseline `c88d53a` |

Per the work order's own revalidation rule ("Re-check current HEAD and implementation before acting; if code has changed, document the delta and revalidate findings") — **no code has changed since the audited baseline; findings revalidate verbatim with first-hand evidence below.**

---

## 2. Findings re-verification (REA, first-hand, file:line evidence)

### AST-S3-01 (P1) — Upload is proxied through PHP — **CONFIRMED**

- `modules/Asset/Application/Commands/InitiateUploadSession.php:28-29` — the docblock itself marks the gap: "the COMPLETE step (or, **later, a presigned PUT — STR-003 seam**) writes bytes." No capability is issued; `handle()` mints the session + server staging key only (`:66-85`).
- `modules/Asset/Presentation/CreatorAssetsController.php:214-215` — complete endpoint validates `uploaded[asset_file]` (multipart), `:224-235` passes `$file->getTempName()` (the PHP temp upload) to the command.
- `modules/Asset/Application/Commands/CompleteUploadSession.php:122` — `$bytes = @file_get_contents($receivedBytesPath);` — the whole file enters PHP memory; `:129` — `$this->storage->put($session->stagingKey->value, $bytes, 'application/octet-stream')` — a binary STRING is handed to storage.
- `modules/Asset/Infrastructure/Adapters/Storage/CurlS3HttpTransport.php:67` — `CURLOPT_POSTFIELDS => $body` (string body on the wire).
- `app/Views/creator/assets/upload.php:87-90` — the browser form is `method="post" enctype="multipart/form-data"` to `/creator/assets/sessions/{id}/complete` — bytes transit the app tier.
- **presignUpload exists but has ZERO production callers:** `S3SigV4Adapter.php:311-331` implements `presignUpload()` (bound to key + method + content-type + TTL); repo-wide grep finds exactly one reference — `tests/unit/Modules/Asset/S3SigV4AdapterTest.php:339`. The seam is implemented and tested but **not wired** into the upload intent, exactly as the work order states.

### AST-S3-02 (P1) — Final object metadata may remain `application/octet-stream` — **CONFIRMED**

- Staging PUT carries the generic MIME: `CompleteUploadSession.php:129` (`'application/octet-stream'`).
- Promotion copy is metadata-blind: `S3SigV4Adapter.php:201-220` — `copy()` sends ONLY `host` + `x-amz-copy-source`; **no `x-amz-metadata-directive: REPLACE`, no `Content-Type`, no `Cache-Control`, no `Content-Disposition`**.
- AWS semantics (verified against the AWS CopyObject API reference): an unspecified metadata directive **defaults to COPY** — the source (staging) metadata, i.e. `application/octet-stream`, is preserved on the final object.
- The DB records the VALIDATED content type at promotion — `ProcessUploadSession.php:236-242` (`promoteKey(contentType: $content->contentType ?? 'application/octet-stream', …)` — `BasicAssetValidator` returns the format's canonical MIME, e.g. `font/woff2`).
- **Net effect: DB/S3 metadata divergence** — the authoritative row says `font/otf`/`application/zip`/… while the S3 object serves `application/octet-stream` (and no disposition/cache policy). Also note the frozen interface bakes the behavior in: `StorageAdapterInterface.php:46-51` — "Adapters SHOULD keep the content type of the source object" — S3-M04 must extend this contract, not just the adapter.

### AST-S3-03 (P1) — No proven cross-field visibility policy — **CONFIRMED**

- `CreatorAssetsController.php:153-161` — `asset_class` and `kind` are independently validated `in_list` fields; any combination passes (e.g. `asset_class=public` + `kind=font-file`).
- `InitiateUploadSession.php:56-62` — the only class-level check is `AssetVisibility::from($finalClass)->isFinalClass()` (excludes `quarantine-staging` only).
- `AssetRules.php:76-86` (KINDS vocabulary) and `AssetVisibility.php:71-78` (final classes) have **no purpose→visibility mapping anywhere in the repo** (grep over modules/ and app/ finds no cross-field gate).
- The work order's §1.2 table (original font/master → private; source bundle/ZIP → private; buyer download → private; staging → quarantine; WOFF2 preview → derived under explicit policy; listing image → derived/public-approved) therefore has **no server-side enforcer today**. The store-side `product_assets.role` link (UNIQUE product/asset/role) does not compensate — role is display/link vocabulary, never an authorization input.

### AST-S3-04 (P1) — Presigned upload URL reuse (design gate for the NEW flow) — **CONFIRMED as design gate**

- `presignUpload()` exists with exactly the right binding surface (key + PUT + content-type + TTL) but is unwired (AST-S3-01 evidence).
- Current retry semantics tolerate re-PUT of the staging key inside the pre-completion window (`CompleteUploadSession.php:52-56` — the staging key "is not a version key, so re-staging it is safe") — acceptable **only** because every PUT transits authenticated PHP. The direct-upload redesign MUST add seal-before-process (the work order's immutable quarantine key / version-ID / conditional-copy requirement) because a presigned PUT URL for the same key remains reusable until expiry.
- Verdict: correctly framed by the work order as a **design gate for S3-M02**, not a current creator-route exposure.

### AST-S3-05/06 (P2) — Memory-heavy validation/scanning/processing — **CONFIRMED**

- `S3SigV4Adapter.php:222-239` — `localReadablePath()` = full-body `get()` → `tempnam` → `file_put_contents` (two full in-memory copies before the scanner ever runs).
- `ProcessUploadSession.php:174` — the validated-stage content check re-reads the WHOLE object as a string (`$this->storage->get(...)`).
- `modules/Delivery/Presentation/DownloadsController.php:123` — the proxied buyer stream does another full-body `get()` (bounded afterwards by `PROXIED_MAX_BYTES`, but the read already happened).
- `BasicAssetValidator.php:53-54/91-92` — `strlen()` + `hash('sha256', …)` over the complete in-memory byte string.
- Mitigations already shipped (must be preserved by S3-M03): AST-DC-06 HEAD-first `sizeBytes()` (`S3SigV4Adapter.php:260-282`) + the pre-read byte-cap guard (`DownloadsController.php:115-121`, defense-in-depth `:129-134`); AST-DC-04 temp-file release guard (`releaseLocalPath`, `:241-258`).

### AST-S3-07 (P2) — Orphan cleanup is best-effort — **CONFIRMED**

- Promotion cleanup: `ProcessUploadSession.php:279-284` (staging key) and `:290-295` (fresh final key on rollback) go through `deleteQuietly()` (`:389-400`) — log-only, **no durable retry record**.
- Session purge: `PurgeExpiredUploadSessions.php:69-88` — the row is conditionally deleted FIRST, then the staging object delete is attempted; a FAILED byte delete has already lost its only DB anchor (the next sweep cannot find it — the docblock's "the next sweep retries the bytes" holds only while a row survives). The `objects_failed` counter and the error log are the entire remediation surface.
- No outbox/retryable cleanup jobs exist for any delete path; no reconciliation sweep exists for (a) missing objects under ready versions, (b) orphaned sealed/final keys, (c) DB/object crash windows (ADR-0037 batches A–C covered the promotion/DB-consistency core — AST-DC-01..07 — but the durable-retry/reconciliation layer is exactly the S3-M09 scope).
- The owner-side EXTERNAL-INTEGRATION-PLAN does not close this (it registers owner drills, not in-app reconciliation).

### AST-S3-08 (P2) — Generic buyer download filename/metadata — **CONFIRMED**

- `modules/Delivery/Application/Commands/RedeemGrant.php:157` — `fileName: sprintf('fontmarket-%s.bin', $grantRef)` — the generic name, verbatim.
- Proxied posture: `DownloadsController.php:147-157` sets `Content-Disposition: attachment` + the version's content type (good) but with the generic filename; no safe product-derived filename exists anywhere.
- Presigned posture: `RequestDownload.php:184` signs a plain GET — **no `response-content-disposition`/`response-content-type` query overrides** are supported by `presign()`/`presignDownload()` (`S3SigV4Adapter.php:288-353`), so the buyer's browser receives the object's own metadata — which AST-S3-02 leaves at `application/octet-stream` with an opaque-key-derived filename. Findings AST-S3-02 and AST-S3-08 compound on this path.
- Positive invariants intact (S3-M08 must preserve): entitlement checks before signing (`RequestDownload.php:87-177` — no entitlement / revoked / not-ready / limit each DENIED AND RECORDED before the throw); the URL is a redirect target only and never persisted (AST-DC-07 — grant row carries mode + expiry; the `2026-12-25-083000_RedactPresignedGrantUrls.php` migration scrubbed history); short TTL via live policy (30..3600s, SET-001).

### AST-S3-09 (P2) — No verified font preview pipeline — **CONFIRMED (stronger: no preview delivery path at all)**

- No WOFF2 subset/derivative generation code exists (repo-wide grep for font-subset/woff2 generation: only the `AssetRules::FORMATS` validation table).
- **No public asset serving route exists anywhere:** `modules/Asset/Config/Routes.php` registers only the creator surface (`/creator/assets*`); Delivery routes are account/session-scoped; the `public` and `derived` visibility classes have **zero delivery endpoints** — a `public`-class object is currently as unreachable as a private master (defense-by-absence, but also feature absence).
- The storefront specimen is client-side text rendering only: `app/Views/storefront/catalog/detail.php:116-128` + `resources/js/specimen.js` (the CAT-005 control + §6.12 analytics beacon; no `@font-face` URL is ever emitted); `SpecimenController.php` is the beacon endpoint only.
- The upload view's own comment (`app/Views/creator/assets/upload.php:9-10`) confirms the intended posture: "the direct-to-storage presigned path is the STR-003 seam, owner-deployed."

---

## 3. Contract-freeze inventory (the S3-M01 characterization scope)

Invariants verified live at HEAD that the migration MUST NOT weaken (each becomes a characterization lane in the S3-M01 batch):

1. **Server-minted opaque keys** — `OpaqueId` + `ObjectKey::forStaging/forFinal`; client filename/extension never becomes a key (`InitiateUploadSession.php:63-69, 88-108`; adapter key-shape assert `S3SigV4Adapter.php:424-429`).
2. **CAS state machine** — `initiated → uploading → uploaded → quarantined → scanning → validated → ready` with fail edges `uploading → failed`, `scanning/validated → rejected`; every step through `updateWhenStatus` + `TransitionGuard`/`UploadTransitions`; atomic pair advance (session + mirrored version, `ProcessUploadSession::advancePair`); concurrent workers lose CAS loudly (AST-DC-02).
3. **TTL enforcement on the write path** — expired sessions refused up-front, row untouched as purge material (`CompleteUploadSession.php:99-106`, AST-DC-08).
4. **Nothing ready before scan** — `hasPassedScan()` asserted inside the promotion transaction (`ProcessUploadSession.php:230-234`, STR-006); scanner seam records the outcome row first.
5. **Version immutability** — `UNIQUE(object_key)`, `UNIQUE(asset_id, version_no)`; promotion mints a FRESH final key (never overwrites — STR-007); failed promotion deletes the fresh key; retry mints another.
6. **Integrity fail-closed** — transport gate (declared size/checksum vs received) and content gate (magic/fourcc/MIME) both reject to terminal states; storage 403s fail closed (`S3SigV4Adapter` — never "missing"/"success").
7. **Outbox + audit in-transaction** (invariant 15) on completion, promotion, grant issue.
8. **Entitlement-before-signing + redaction** — §2 AST-S3-08 posture; URL never persisted; buyer scope from ActorContext (invariant 8: foreign ref ⇒ same `GrantNotFound`, no existence reveal); DEL-001 atomic redemption; lazy TTL expiry + sweep.
9. **Adapter posture** — HARN-08 canonical-endpoint fail-closed at construction; no AWS SDK dependency (ADR-0022 hard rule); env-driven adapter selection (`AdapterSelection`).
10. **Visibility roots** — four classes map to key roots; `quarantine-staging` never lands on an asset row; `private-master`/`quarantine-staging`/`derived` roots never publicly served (STR-001).

---

## 4. PK/FK property audit (migrations — user-mandated)

Scope this batch: **read-only audit; zero schema paths touched** (docs-only commit; `migrations:gate` manifest unchanged by construction).

| Table | PK | FKs | Notes |
| --- | --- | --- | --- |
| `assets` | `id` BIGINT(20) UNSIGNED AI | `user_id` → `users.id` (INT match) | `current_version_id` deliberately FK-free (circular with `asset_versions`) — app-enforced, documented in the migration |
| `asset_versions` | `id` BIGINT AI | `asset_id` → `assets.id` (RESTRICT default, documented), `uploaded_by` → `users.id` | `UNIQUE(object_key)` (write-once), `UNIQUE(asset_id, version_no)` |
| `asset_upload_sessions` | `id` BIGINT AI | `user_id` → `users.id`, `asset_id` → `assets.id` (nullable), `product_id` → `products.id` (nullable), `asset_version_id` → `asset_versions.id` (nullable, RESTRICT — DB-FK-001, added with fail-loud orphan preflight) | `UNIQUE(staging_key)`; `KEY(expires_at)` purge anchor |
| `asset_scan_results` | `id` BIGINT AI | `asset_version_id` → `asset_versions.id` | immutable evidence rows (created_at + scanned_at only) |
| `product_assets` | `id` BIGINT AI | `product_id` → `products.id`, `asset_id` → `assets.id`, `asset_version_id` → `asset_versions.id` | `UNIQUE(product_id, asset_id, role)` — exact version pin (STR-007) |

- **Type discipline verified:** module-row PKs are BIGINT and every cross-module FK is type-matched (`user_id` INT(11) UNSIGNED ↔ `users.id` INT; the DB-FK-002 lesson is encoded in `AddMissingForeignKeys` with driver-aware alignment — MySQLi MODIFY vs SQLite skip).
- **Orphan preflight fail-loud** is the migration house rule (throw BEFORE the FK exists — data incidents are never silently cleaned inside a migration).
- **CI gate:** `migrations:gate` (inventory 45 files / 19 namespaces, clean-DB pre-check, post schema manifest + FK/unique floors, history=inventory, no pending) — PASSED at HEAD.
- **Forward schema-impact forecast (for the implementer, not this batch):** S3-M06 (derived preview with parent linkage) and S3-M09 (durable cleanup retry records) are the only checkpoints that may require NEW migrations; both must reuse this discipline (BIGINT unsigned PKs, type-matched FKs, orphan preflight, named reversible drops, `EXPECTED_TABLES`/manifest updates). Preview parent-linkage could potentially reuse the `product_assets.role` vocabulary — a design decision gated on S3-M06's plan and the work order's stop-conditions (no Asset/Delivery contract redesign without an approved ADR).

---

## 5. Business-flow map (audited end-to-end)

```
CREATOR UPLOAD (current, PHP-proxied)
  POST /creator/assets/upload-intents  (CreatorAssetsController::initiate)
    └─ InitiateUploadSession: authorize ASSETS_UPLOAD → session row `initiated`
       + server staging key (ObjectKey::forStaging(OpaqueId))       [no presign issued]
  POST /creator/assets/sessions/{id}/complete  (multipart asset_file)
    └─ CompleteUploadSession: TTL check → CAS→`uploading` → file_get_contents
       → storage->put(stagingKey, bytes, application/octet-stream)
       → transport gate (size/checksum vs declared) → fail? `uploading→failed`
       → resolve draft/declared asset → version row `uploaded` (staging key)
       → outbox(asset.uploaded) + audit, ONE transaction → CAS→`uploaded`
  ProcessUploadSession (sync MVP; queue-worker seam for real AV):
    CAS pair → `quarantined` → `scanning`
    scanner.scan(localReadablePath(...) — full-body temp materialize, AST-DC-04 release)
    → scan row; fail? `scanning→rejected`
    CAS → `validated`; content validation (full-body get(): magic/fourcc/mime/size/sha)
    fail? `validated→rejected`
    promote: mint FRESH final key (class root) → storage->copy(staging→final)
             [no metadata replacement — AST-S3-02]
    → tx: hasPassedScan assert → version ready (validated MIME into DB)
    → assets.current_version_id → session ready → outbox+audit → commit
    → deleteQuietly(staging)  [best-effort — AST-S3-07]

BUYER DELIVERY
  POST /account/downloads/{entitlementId}  (DownloadsController::request)
    └─ RequestDownload: buyer-scoped entitlement read → revoked/not-ready/limit
       denials RECORDED FIRST → policy limits → presign GET (TTL 30..3600 live)
       → grant row (mode+expiry, NEVER the URL — AST-DC-07) + events + outbox, one tx
       → presigned? redirect to short-TTL URL (no response overrides — AST-S3-08)
       → proxied?    redirect to stream route
  GET /account/downloads/{entitlementId}/latest  (DownloadsController::stream)
    └─ latestActiveForBuyer → RedeemGrant: lazy expiry → atomic markRedeemed
       (DEL-001) → event + audit → RedeemedDownload{key, contentType,
       fileName: fontmarket-<ref>.bin} → sizeBytes HEAD guard (AST-DC-06)
       → full-body get() → attachment response (generic filename)

LIFECYCLE / CLEANUP
  hourly asset:purge-sessions (PurgeExpiredUploadSessions): conditional row
  delete first → best-effort staging delete → audit row (row-first = failed
  byte deletes lose the anchor — AST-S3-07)
  delivery:expire-grants sweep + lazy expiry in RedeemGrant

ADJACENT FLOWS (frozen by the work order; audited in prior batches — untouched)
  order → payment (PayPal MOCK-CONTRACT + owner steps, ADR-0021) → settlement
  → entitlement issuance (IssueEntitlementsForOrder, caller-owned tx) → license
  snapshots; catalog publish/moderation (ProductSubmittedForReview…); finance
  ledger/payout; engagement (ADR-0026). No payment/order/license/payout rule
  may change in the S3 migration — verified none are touched by S3-M01..M10's
  read paths.
```

**Flow verdict:** the machine is internally consistent, CAS-fenced, and auditable at every state change; the nine findings are the exhaustive gap set for the direct-upload migration, and none of them requires touching the adjacent flows.

---

## 6. Production-readiness assessment

| Dimension | State at HEAD | Verdict |
| --- | --- | --- |
| CI scale/measurement | Tests 1897/8700 + 37 env-gated skips; Security 260/834; MysqlConcurrency 37/2292 zero skips; migrations:gate PASSED; composer audit 0; Vite | GREEN (runs `51978051075` / `51978050996` @ `09ce5c8`) |
| Harness | HARN-01..08 agent-side CLOSED; HARN-09 static contract VERIFIED / runtime matrix BLOCKED (registry access, owner-side HARN-10) | OPEN — owner |
| Storefront | agent-side remediation complete (FM-ST-01..04/07/09..11/13/15 closed); remaining gates owner-side (FM-ST-12 deliverability, FM-ST-05/06/08 decisions, FM-ST-14 k6, browser/VLM pass) | HOLD — owner |
| Asset/S3 (this audit) | 9 findings confirmed; S3-M01..M10 plan assessed §8; implementation NOT started (correct — audit-first boundary) | **NOT PRODUCTION-READY for direct upload until S3-M02..M10 + owner verification** |
| Security posture | fail-closed adapters (HARN-08 canonical endpoint, 403 denial), key-shape asserts, entitlement-before-sign, URL redaction, PK/FK floors | Strong baseline; AST-S3-03 policy gap is the top server-side authorization risk |

**Scale/measurement test protocol for future batches** (unchanged house rule): local PHP unavailable — GitHub Actions is the sole executor; RED-phase evidence = a tests-only commit whose CI run captures the predicted assertion failures; GREEN evidence = full suite + Security + MysqlConcurrency + migrations:gate + composer audit + vite, run IDs recorded in the closure ledger row.

---

## 7. Production-gap register (owner-side; all `PENDING_PRODUCTION_VERIFICATION`)

| ID | Description | Risk | Trigger | Owner role | Acceptance evidence |
| --- | --- | --- | --- | --- | --- |
| PG-S3-01 | AWS IAM least-privilege + bucket Block Public Access + versioning/lifecycle posture (WAV-01) | High | Before first production object write | Owner/infra | IAM policy + BPA state + bucket settings screenshots/log excerpts in CHECKPOINTS.md |
| PG-S3-02 | Real-bucket drill: presigned PUT/HEAD/copy-with-REPLACE/GET-with-overrides/delete-retry (EXTERNAL-INTEGRATION-PLAN §2 owner steps) | High | After S3-M04/M08 land | Owner | Drill log + object listings under staging/final roots |
| PG-S3-03 | CDN topology decision (Option B default: Cloudflare + private master / preview origin split; multi-bucket storage locator if chosen) + real CORS + cache rules for `font/woff2` | High | S3-M07 | Owner | Documented topology decision + CDN config export |
| PG-S3-04 | Real ClamAV clamd (ADR-0023 owner steps — protocol-level mock only in CI) | High | Before production scan acceptance | Owner/infra | Live scan verdicts on EICAR + clean samples |
| PG-S3-05 | Email deliverability (FM-ST-12 owner gate: SPF/DKIM/DMARC, bounce handling, real delivery) | Medium | Production email posture | Owner | Deliverability evidence pack |
| PG-S3-06 | HARN-09 runtime matrix (registry access / runbook §5 evidence pack; HARN-10) | Medium | Release gate | Owner | All-healthy compose ps + drill evidence attached to CHECKPOINTS.md |
| PG-S3-07 | PayPal owner-sandbox/production steps + IDR route decision (ADR-0021; DEC-IDR-PAYMENT-ROUTE) | High | Payment go-live | Owner/PO | Sandbox + production verification records |
| PG-S3-08 | Storefront browser/VLM pass + k6 staging run (FM-ST-14) | Medium | Storefront release | Owner/QA | VLM visual report + k6 results |
| PG-S3-09 | Post-migration production performance/cost (direct-upload concurrency, worker limits, temp disk quotas) | Medium | After S3-M03+ in staging | Owner | Load/cost measurements vs limits |
| PG-S3-10 | WOFF2 subsetter toolchain selection + license ratification (S3-M06 pin; binary-preview policy per license) | Medium | S3-M06 | Owner/PO | Toolchain decision + license review note |

No local test closes any of these; CI green never implies owner verification.

---

## 8. Work-order checkpoint plan assessment (S3-M01..M10)

Architect review of the plan against the code reality:

- **S3-M02 (presign + sealing)** — `presignUpload()` already satisfies the capability-shape requirements (bound key/method/content-type/TTL); the work is wiring + HEAD verification + seal-to-immutable-quarantine + async staging cleanup. The response-contract sketch in the work order adapts cleanly to the existing session row (no breaking API change needed — additive fields on the initiate response).
- **S3-M03 (streaming)** — `StorageAdapterInterface` extension is **backward-compatible by design** (add `readToStream`/`downloadToFile`; keep `get()`); the interface docblock's own evolution history (AST-DC-04/06 seams were added the same way) establishes the additive-extension precedent.
- **S3-M04 (metadata-aware promotion)** — requires extending `copy()` with a `CopyObjectOptions`-style parameter AND updating the interface docblock line that currently mandates source-content-type preservation; SigV4 canonicalization must cover the new headers (the signer's header map already generalizes).
- **S3-M05 (safe package processor)** — today's validation is single-file magic/fourcc only; ZIP entry safety, bounded extraction, font parsing are all NEW (no existing surface conflicts).
- **S3-M06..M08** — preview derivative + CDN/CORS + buyer filename: all green-field; the only shared-surface risk is `RedeemGrant`/`DownloadsController` (filename derivation) — additive.
- **S3-M09 (durable cleanup)** — composes with the existing outbox pattern (Notification module) rather than inventing a new one — the plan's "prefer existing outbox/job pattern" is implementable as-is.
- **S3-M10 (local S3 proof + gap register)** — this audit §7 seeds the register; the MinIO compose stack (HARN-09) provides the local integration venue.
- **Stop-conditions** (work order §8 "Stop and report if…") — none currently triggered at HEAD: HARN-01..08 surfaces are frozen and untouched by any planned checkpoint; no Asset/Delivery public contract change is required by M01–M05 (M06's parent linkage may require an ADR — pre-flagged §4); no CDN topology change is assumed (Option B default preserves Cloudflare); no production credentials are needed for any checkpoint.

---

## 9. Disposition

- **ASSET-S3 scope: AUDIT COMPLETE — nine findings VERIFIED at HEAD `09ce5c8` (zero drift vs the work-order baseline); implementation NOT started (audit boundary).**
- Next agent-side batch: **S3-M01 contract freeze** — plan `docs/plans/2026-12-27-asset-s3-m01-contract-freeze.md`.
- Ledger rows recorded: PROGRESS (batch row), MEMORY (lessons), SDD_LEDGER (decision-log + risk register + change log).
- Release gate: **REMAINS OPEN** — owner-side register §7 is the closure path; a green CI alone never closes a production gap.

*Append-only discipline: this document records the 2026-12-27 audit state at `09ce5c8`; later batches append dated sections, never rewrite history.*

---

## 10. Batch closure — CI feedback (2026-12-27)

- Pushed: `b07e8c9` (docs-only: 7 files, 1302 insertions — 4 new audit/plan files + 3 ledger rows; zero source/schema paths).
- **CI-GREEN first pass: run [51984418880](https://github.com/aqrorder-spec/fontmarket/actions/runs/51984418880) @ `b07e8c9` — Tests 1897 / 8700 assertions + 37 env-gated skips (IDENTICAL to the pre-batch baseline — a docs-only batch adds zero lanes, which is itself the no-collateral proof); Security OK 260/834; MysqlConcurrency OK 37/2325 (the recorded assertion-count variance observation — same test count as the baseline's 37/2292 with zero code change); `migrations:gate` inventory/pre/post PASSED (evidence artifact 17926252582); composer audit exit 0, 0 vulnerabilities; Vite built.**
- HARN-09 lane: run [51984418799](https://github.com/aqrorder-spec/fontmarket/actions/runs/51984418799) @ `b07e8c9` success — static compose-contract PASS, runtime matrix still BLOCKED (registry access, owner-side HARN-10) — unchanged, as expected for a docs-only batch.
- Audit boundary verified post-push: `git diff 09ce5c8..b07e8c9 --stat` touches only `docs/**` (7 files); HARN-01..08 surfaces byte-identical; no PHP/schema paths (PK/FK audit was read-only §4).
- Disposition: **ASSET-S3 Batch A (audit) CLOSED agent-side; implementation NOT started (the work order's execution boundary stands until the owner authorizes the implementation batches — S3-M01 plan ready).**

## 11. S3-M01 batch closure — the contract freeze (2026-12-27)

- Plan: `docs/plans/2026-12-27-asset-s3-m01-contract-freeze.md` (CF-01..CF-10 + guard lanes, CI-sole-executor, freeze-only boundary).
- Lanes: 12 @ `tests/characterization/AssetS3ContractFreezeTest.php` — the SQLite feature lane with REAL commands over the REAL module repositories (the FM-ST-15 staging precedent): CF-01 lifecycle walk; CF-02 transport mismatch fails closed; CF-03 TTL refusal; CF-04 scan-before-ready; CF-05 ready immutability + append-only versions; CF-06 entitlement-before-signing (denial recorded first); CF-07 grant redaction (no URL-shaped value in ANY column); CF-08 redemption atomicity; CF-09 purge idempotency + WHERE-clause race; CF-10 visibility roots + quarantine never creator-supplied; GUARD-A presignUpload() unwired outside its 3 adapter definitions (recursive modules/+app/ scan); GUARD-B the audit books consistent.
- Execution trail (CI is the sole executor): `476d17d` — file-load fatal (the un-imported `CodeIgniter\Test\DatabaseTestTrait` resolved to the current namespace; run 51989036838); `cab92e4` — **CF-01..CF-10 GREEN against the UNCHANGED implementation on their first executed run** (run 51989301904, Tests 1909/8808; the 2 failures were the guard lanes' OWN comparison bugs — absolute runner pathnames vs the repo-relative allowlist, and the literal `AST-S3-06` token vs the report's combined `AST-S3-05/06` documented form); `b266392` — the guard-lane fixes, lane-side only, zero app paths.
- **GREEN: CI run [51989881148](https://github.com/aqrorder-spec/fontmarket/actions/runs/51989881148) @ `b266392` — Tests 1909 / 8812 assertions + 37 env-gated skips (the 1897/8700 baseline + this batch's 12 lanes); Security OK 260/834; MysqlConcurrency OK 37/2274; `migrations:gate` inventory/pre/post PASSED (manifest unchanged — no schema paths, PK/FK audit N/A); composer audit exit 0; Vite built.** HARN-09 lane: run [51989881087](https://github.com/aqrorder-spec/fontmarket/actions/runs/51989881087) @ `b266392` success (runtime matrix still owner-blocked — unchanged).
- Freeze boundary verified: the batch changed only `tests/characterization/**`; HARN-01..08 surfaces untouched; ADR-0037 consistency tests green (inside the 1909).
- Protected interfaces/transitions (the S3-M02+ net, now machine-checked): the upload-session machine (initiated→uploading→uploaded→scanning→validated→ready|rejected|failed, terminal-fail never publishable); the transport gate (declared size + checksum); the TTL refusal (AST-DC-08); scan-before-ready (STR-006); ready-key immutability + append-only version numbering (STR-007); entitlement-before-signing with denial-recorded-first (STR-008); grant redaction (AST-DC-07); atomic redemption (DEL-001); the WHERE-clause purge race + idempotency (AST-DC-01); visibility roots + the quarantine root never creator-supplied (STR-001/002). GUARD-A additionally proves `presignUpload()` remains unwired in production code — the wiring is exactly S3-M02's scope, so the freeze boundary is enforced by the suite itself from now on.
- Disposition: **S3-M01 agent-side CLOSED (CI-GREEN). The next checkpoint is S3-M02 — direct presigned upload + immutable sealing (AST-S3-01/AST-S3-04). The release gate REMAINS OPEN (owner register §7, all `PENDING_PRODUCTION_VERIFICATION`).**

## 12. S3-M02 batch closure — direct presigned upload + immutable sealing (2026-12-27)

- Plan: `docs/plans/2026-12-27-asset-s3-m02-direct-presigned-sealing.md`; baseline `21449c4` (the S3-M01 freeze closure).
- **Addresses AST-S3-01 (upload proxied through PHP) + AST-S3-04 (presigned URL reuse) for the direct posture.**
- RED (tests-only, run [51992520211](https://github.com/aqrorder-spec/fontmarket/actions/runs/51992520211) @ `7d55963`): 9 errors (class-absent `IssueUploadCapability` + the `CompleteUploadSession` ArgumentCountError) + 8 failures (route 404s) — exactly the predicted absence shapes.
- GREEN loop: `3f89726` (run 51993692883 — the proxied-path seal copy exhausted the scripted S3FakeTransport, 4+4) → **the seal became DIRECT-ONLY** (the reuse hazard exists only where a presigned URL pointed at the staging key; the proxied path keeps the frozen classic behavior with zero extra transport calls) + two lane-side bug fixes (stale-entity versionId reads; CI4 TestResponse's silent-NULL `getBody()`) → `b991db6` (run 51995254590 — the `null ?? 'unset'` coalescing trap) → **GREEN `dc3b555` (run [51996135609](https://github.com/aqrorder-spec/fontmarket/actions/runs/51996135609)): Tests 1927 / 8872 + 37 env-gated skips (the S3-M01 baseline + this batch's 18 lanes); Security 260/834; MysqlConcurrency 37/2290; `migrations:gate` inventory/pre/post PASSED (manifest unchanged — zero schema paths, PK/FK N/A); composer audit 0; Vite built.** HARN-09 lane: run [51996135647](https://github.com/aqrorder-spec/fontmarket/actions/runs/51996135647) success.
- Surface: `UploadCapability` DTO + `IssueUploadCapability` (the ONE sanctioned `presignUpload()` wiring site — the S3-M01 GUARD-A allowlist names it, so the wiring is itself machine-enforced) + `GET /creator/assets/sessions/{id}/capability` (JSON; 200 presigned | 200 proxied-fallback | 404 foreign/unknown | 409 non-active | 403 denied; the URL exists ONLY in the response — AST-DC-07) + `CompleteUploadSession::handle(actor, id, ?path)` (direct mode: existence → `sizeBytes()` HEAD-seam size gate BEFORE the byte read → measured checksum; seal: copy to a NEW server-minted quarantine key PRE-commit, version row anchors the SEALED key, staging object deleted POST-commit best-effort) + the controller direct-complete mode + the view's progressive-enhancement direct button.
- S3-M02 acceptance: creator flow uses `presignUpload()` ✓; binary bypasses PHP application memory in the direct posture ✓ (the proxied fallback is retained BY DESIGN for non-presigning adapters — API compatibility); completion verifies existence/size/checksum ✓; exact verified bytes sealed before scan ✓; reusable staging URL cannot mutate sealed bytes ✓ (sealed key differs from the staging key + the staging object is deleted); signed URLs absent from DB and logs ✓; existing CAS/state contracts unchanged ✓ (the CF-01..CF-10 freeze net green inside the 1927).
- Forward risks recorded: the post-seal re-PUT staging orphan + the failed staging delete + the sealed copy orphan on a rolled-back transaction are the **S3-M09 reconciliation inputs** (best-effort deletes only in this batch); the full-body `get()` verification read is the S3-M03 streaming seam's replacement target.
- Disposition: **S3-M02 agent-side CLOSED (CI-GREEN). Next checkpoint: S3-M03 — streaming and bounded processing (AST-S3-05/06). The release gate REMAINS OPEN (owner register §7).**

## 13. S3-M03 batch closure — streaming + bounded processing (2026-12-27)

**Batch ASSET-S3-D** (work order §5 S3-M03; plan `docs/plans/2026-12-27-asset-s3-m03-streaming-bounded-processing.md`; baseline = the S3-M02 closure `7ed6400`, CI `51997140626` + harn09 `51997140639` green, verified first-hand via the GitHub API).

- All five AST-S3-05/06 source claims re-verified first-hand at the baseline: `S3SigV4Adapter::localReadablePath()` (the `get()` → `tempnam` → `file_put_contents` double in-memory copy), `ProcessUploadSession:174` (the validated-stage whole-object string read), `DownloadsController:123` (the full-body proxied buyer read), `BasicAssetValidator` (`strlen`+`hash` over the whole byte string), and the S3-M02 closure's own forward marker at `CompleteUploadSession:202` ("S3-M03 replaces the full-body string").
- **Lanes** (25 new): `S3StreamingReadTest` (7) — the `readToStream()` primitive's contract: the streamed destination holds exactly the object bytes, the buffered `send()` lane is never involved (`streamCalls`/`bufferedCalls` separated in the fake), 404/5xx map fail-closed, the in-flight cap aborts with the typed exception (S3 + local adapter lanes); `S3BoundedMaterializationTest` (7) — the HEAD-first pre-download refusal with ZERO byte transfers, the streamed temp file, the no-residue finally-cleanup, the per-process concurrency budget (refusal BEFORE any network I/O; release restores the budget), `TemporaryWorkspace::sweepStale()` crash recovery (stale-only); `ValidatorFileLanesTest` (7) — the drift-lock: for the SAME material the file lanes produce identical verdicts/violation strings/pass facts vs the frozen bytes lanes, plus the exact-wording failure lanes and the webp FourCC-from-file; `StreamingProcessingTest` (3, integration) — `get()` NEVER called on the full proxied+direct lifecycles over the real commands + a spy-wrapped REAL local adapter, ONE materialization serving the scanner AND the content gate, `releaseLocalPath` on success AND on the scanner-reject throw path, the promoted version facts identical (CF-01 preserved), a rejected session never ready; `ProxiedStreamSizeGuardTest` (+1, 3 total) — the NEW indeterminate-size lane (sizeBytes null + oversized object ⇒ the in-flight cap aborts with the SAME guard view; the worker never holds > PROXIED_MAX_BYTES; the in-bounds lane's read proof migrated get()→readToStream).
- **Implementation**: `StorageAdapterInterface::readToStream(key, $destination, ?maxBytes)` (the S3-M03-sanctioned additive interface extension reserved by S3-M01's acceptance note; ALL 13 implementers updated atomically — 3 module adapters + 10 test doubles, 3 of them hidden behind fully-qualified `implements` clauses) + `S3HttpTransport::sendToStream()` (cURL: a counting write callback — every chunk written completely, short fwrites retried, over-cap chunks refused which aborts the transfer as `S3TransportFailure::forSizeCap` with the `isSizeCap()` marker; fake: 8KB-chunk contract simulation with the same cap) + `S3SigV4Adapter::localReadablePath()` = register (concurrency budget, BEFORE any network I/O) → HEAD size gate (missing ⇒ `missingObject`; over the workspace bound ⇒ the typed pre-download refusal with ZERO bytes transferred) → streamed materialization → failure ⇒ unlink + budget back; `TemporaryWorkspace` (budget 4 / bound `AssetRules::MAX_UPLOAD_BYTES` / `sweepStale()` TTL sweep + the hourly `asset:sweep-temp-files` spark command, Tasks.php-registered) + the two whole-body reads retired (`CompleteUploadSession` direct lane measures from the bounded local file via `checkTransportFile`; `ProcessUploadSession` runs the content gate on the SAME single materialization — `validateContentFile` with a BOUNDED magic probe (one read of the longest prefix the rule set can ever inspect), the finally widened over success/rejection/crash-abort, the resumable validated-only entry materializes once) + `DownloadsController` streams through the capped seam into a bounded `php://temp` (an indeterminate sizeBytes can no longer overflow the worker; the post-read strlen defense retained deliberately) + `FileValidationInput` VO + the validator's shared comparison core (the file lanes cannot drift from the frozen wordings).
- **Execution trail** (CI sole executor): RED `4132e06` (run [52031995250](https://github.com/aqrorder-spec/fontmarket/actions/runs/52031995250) FAILED on the tests step as predicted — with a first-diagnosed file-load fatal: the RED spies EXTENDED the final `LocalFilesystemAdapter`; fixed with composition wrappers, the CountingStorage precedent) → GREEN `cb62437` (run 52033055377 — fatal #2: three MORE hidden implementers behind fully-qualified `implements` clauses in `HarnessDrillTest`) → `7e5fdc4` (run 52033783327 — fatal #3: the composition spy referenced the interface without the file's `use` statement) → `db5d2cc` (run 52034475891 — the suite finally RAN: 1952/8969 with 32 errors; root causes: the S3-M03 factories appended OUTSIDE `StorageAdapterException`'s class body (a parse error cascading through every storage-touching lane — brace COUNTS stay balanced while methods sit outside the class, so the batch's own balance checker could not catch it; the file rewritten whole) + `transportGateFromFile()`'s un-imported `ValidationResult` return type) → `8aa7b73` (run 52036629336 — 9 errors + 5 failures, three root causes: the lanes' own 21-character opaque key vs the frozen 22-char pattern (8 error lanes + 4 assertion lanes reduce to one character); `UploadObjectHygieneTest`'s scripted PRE-S3-M03 conversation (GET-scan + GET-validator) re-scripted to `['PUT','HEAD','GET','PUT','DELETE']` — the lane got STRONGER: `streamCalls == 1` + the streamed flag prove the second whole-body GET gone from the remote conversation) → `e894283` (run 52037456976 — 0 errors 0 failures, 2 risky: two catch blocks without assertions; both now assert the typed refusal's exact cap message).
- **GREEN**: ci run [52037456976](https://github.com/aqrorder-spec/fontmarket/actions/runs/52037456976) @ `e894283` — **Tests 1952 / 8997 + 37 env-gated skips (the 1927/8872 S3-M02 baseline + this batch's 25 lanes, +125 assertions); Security 260/834; MysqlConcurrency 37/2297 zero skips (the recorded assertion-count variance observation); `migrations:gate` inventory/pre/post PASSED (manifest unchanged — zero schema paths, PK/FK audit N/A per the plan); composer audit 0; Vite built; the in-suite `harness:drill` PASSED.** HARN-09 lane: run [52037456902](https://github.com/aqrorder-spec/fontmarket/actions/runs/52037456902) success.
- **Boundary proof**: `git diff 7ed6400..e894283` touches zero HARN-01..08 production surfaces (no workflows, no scripts/harness, no app/Common/Harness — only the drill's TEST doubles gained the interface's new no-op method, the harness production code byte-identical) and zero schema paths.
- **S3-M03 acceptance** (work order §5): main processing path stream/file-based ✓ (ONE bounded materialization serves scan + validation; the direct-completion verification read measures from the local file); no unbounded full-object string allocation in processing ✓ (`get()` retired from ProcessUploadSession/CompleteUploadSession-direct; `localReadablePath` streams; the delivery read capped in-flight); temp files cleaned/recovered on success, failure, and crash ✓ (the finally + the no-residue lanes + the hourly stale sweep command); checksum/scanner/ready-state contracts preserved ✓ (the drift-lock lanes + CF-01..CF-10 + SealedCompletion/capability nets green inside the 1952; the UploadObjectHygiene conversation is the only characterization that migrated, exactly because its frozen CONTRACT — the remote conversation — is what this checkpoint deliberately changed).
- Forward risks recorded: the cURL write-callback cap is enforced per-chunk (a single chunk larger than the whole cap aborts before ANY byte is buffered — safe); a genuine disk-full write failure with a cap set reports on the conservative typed refusal path (documented in the transport docblock); `php://temp` delivery bounds memory at PROXIED_MAX_BYTES by policy (the presigned posture remains the owner's zero-worker-cost lane); AST-S3-02 metadata-aware promotion (S3-M04), AST-S3-07 durable retry/reconciliation (S3-M09), AST-S3-08 buyer filename/response overrides, AST-S3-09 preview pipeline stay open on the register.
- Disposition: **S3-M03 agent-side CLOSED (CI-GREEN). Next checkpoint: S3-M04 — metadata-aware promotion (AST-S3-02). The release gate REMAINS OPEN (owner register §7).**

## 14. S3-M04 batch closure — metadata-aware promotion (2026-12-27)

**Batch ASSET-S3-E** (work order §5 S3-M04; plan `docs/plans/2026-12-27-asset-s3-m04-metadata-aware-promotion.md`; baseline = the S3-M03 closure `5bbee3a`, CI `52038449501` + harn09 `52038449494` green, verified first-hand via the GitHub API).

- All AST-S3-02 source claims re-verified first-hand at the baseline: the staging PUT's generic `application/octet-stream` (`CompleteUploadSession`), the metadata-blind `S3SigV4Adapter::copy()` (host + `x-amz-copy-source` ONLY — no directive, no Content-Type/Content-Disposition/Cache-Control), the AWS CopyObject COPY-default semantics, and the frozen interface docblock's own "Adapters SHOULD keep the content type of the source object" wording that baked the divergence into the CONTRACT — S3-M04 extended the contract, not just the adapter, exactly as the audit required.
- **Implementation**: `StorageAdapterInterface::copy()` gains `?CopyObjectOptions` — the docblock now states BOTH postures (options-less = the AWS COPY default = the frozen legacy contract = the S3-M02 seal posture; REPLACE = the caller's validated metadata stamped on the target, every header inside the SigV4 canonical request). New `CopyObjectOptions` readonly VO (directive + nullable contentType/contentDisposition/cacheControl; `replace()` named constructor; `metadataHeaders()` — only the SET facts ride the wire) + `MetadataDirective` enum {COPY, REPLACE}. `S3SigV4Adapter::copy()` sends `x-amz-metadata-directive: REPLACE` + the metadata headers through the SAME signed header map the signer already canonicalizes over — the Authorization `SignedHeaders` list now names every metadata header (T-S3-014: the canonical request covers EXACTLY the wire headers; ONE parser, zero drift). `ProcessUploadSession::promote()` hoists ONE `$contentType` variable that feeds BOTH the copy's REPLACE facts AND the ready row's `promoteKey()` — the DB row and the final object agree BY CONSTRUCTION (the AST-S3-02 DB/S3 divergence closed at the seam). Policy constants on `AssetRules`: `FINAL_OBJECT_DISPOSITION = 'attachment'` (nothing renders inline until an APPROVED preview surface exists — inline is preview-only per work order §3.4; S3-M06/M07 refine) + `FINAL_OBJECT_CACHE_CONTROL = 'private, max-age=0, must-revalidate'` (the conservative private-master posture). `LocalFilesystemAdapter` accepts the options byte-identically (a filesystem has no metadata store — the row stays the authority locally); `S3SigV4UnavailableAdapter` stays fail-closed; 12 test doubles updated ATOMICALLY with the optional parameter + delegating pass-through + imports (the S3-M03 enumeration lesson — the `implements` grep re-run before the batch confirmed exactly 13 implementer files, zero hidden).
- **Execution trail** (CI sole executor): RED `16174aa` (run [52099672338](https://github.com/aqrorder-spec/fontmarket/actions/runs/52099672338) FAILED exactly as predicted — Tests 1961, Errors 6 × `Class "Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions" not found`, Failures 2 = the PromotionMetadata assertion lanes; the legacy frozen-contract lane PASSED against the UNCHANGED adapter — the freeze proof) → GREEN `edc669e` (run [52100306898](https://github.com/aqrorder-spec/fontmarket/actions/runs/52100306898) **SUCCESS FIRST PASS — zero CI-feedback rounds**).
- **GREEN evidence** (run 52100306898): main suite **Tests 1961 / 9041 assertions + 37 env-gated skips** (the 1952/8997 M03 baseline + this batch's 9 lanes); Security 260/834; MysqlConcurrency 37/2303 zero skips (the recorded assertion-count variance observation continues); `migrations:gate` inventory/pre/post PASSED (manifest unchanged — zero schema paths, PK/FK audit N/A per the plan); composer audit exit 0; Vite built; the in-suite `harness:drill` PASSED. HARN-09 lane: run [52100306892](https://github.com/aqrorder-spec/fontmarket/actions/runs/52100306892) success.
- **S3-M04 acceptance** (work order §5): final S3 metadata matches validated DB metadata ✓ (ONE variable → row + object, the PromotionMetadata agreement lane); known MIME never left at `application/octet-stream` ✓ (T-S3-013: the WOFF2 lane stamps `font/woff2`); local S3-compatible copy behavior tested ✓ (the byte-identical REPLACE lane over the REAL LocalFilesystemAdapter); SigV4 canonicalization tested ✓ (T-S3-014: the SignedHeaders proof over the scripted transport); ready only after successful promotion ✓ + idempotent retry with no mutable conflicts ✓ (the copy-500 lane: validated, never ready; the retry mints a FRESH final key carrying the same REPLACE metadata, STR-007 intact).
- Boundary proof: the S3-M02 seal copy stays options-less (COPY default); the S3-M03 conversation method sequences are unchanged (`['PUT','HEAD','GET','PUT','DELETE']`); git diff `16174aa..edc669e` touches zero HARN-01..08 production surfaces and zero schema paths.
- Forward risks recorded: none new. AST-S3-08 (buyer filename + signed-GET `response-content-disposition`/`response-content-type` overrides) remains S3-M08's delivery-side lane — the object-level `attachment` disposition here is the DEFAULT posture only; the real-bucket REPLACE verification is owner-side (PG-S3-02, after S3-M04/M08 per the register).
- Disposition: **S3-M04 agent-side CLOSED (CI-GREEN, first pass). Next checkpoint: S3-M05 — safe font package processor (ZIP entry safety, bounded extraction, font parsing — the AST-S3-02 packaging sibling surface). The release gate REMAINS OPEN (owner register §7).**

## 15. S3-M05 batch closure — the safe package processor (2026-12-27)

**Batch ASSET-S3-F** (work order §5 S3-M05; plan `docs/plans/2026-12-27-asset-s3-m05-safe-package-processor.md`; baseline = the S3-M04 closure `50df2cb`, CI `52101241761` + harn09 `52101241725` green, verified first-hand via the GitHub API).

- **Addresses the AST-S3-09 foundation + the T-S3-015/016/017/018 matrix lanes:** a DEEP content gate now runs behind the magic-byte gate on BOTH validator lanes (bytes + local file — one shared scan core, identical verdicts by construction). Archives: a pure-PHP ZIP central-directory scan (deliberately NOT ext-zip — the CI runner's extension set is frozen at `mbstring, intl, sqlite3, pdo_sqlite`, zero composer changes) deciding every verdict from DECLARED facts BEFORE any extraction — a zip bomb never inflates one byte: malformed structures (missing EOCD / central directory out of file bounds / entry-signature or count mismatch / multi-disk / zip64 markers / truncated records), encrypted entries, unsafe names (traversal on either separator, absolute, drive letters, NUL/empty), symlink/special Unix modes, unsupported compression methods, nested archives, per-entry ratio bombs, aggregate uncompressed bombs, entry-count bombs. Fonts: sfnt/WOFF/WOFF2 table-directory parsing beyond the magic prefix — numTables sanity, directory/record bounds, records after the directory, the mandatory `head` table, WOFF/WOFF2 reserved/length/totalSfntSize ceilings (T-S3-018: a spoofed body with a valid magic prefix is now rejected).
- **DISCOVERED DEFECT fixed in-batch (the RED run caught it):** the `AssetRules` woff2 magic was the typo `774F3232` ('wO22') instead of `774F4632` ('wOF2' — W3C WOFF 2.0): NO real WOFF2 file could ever pass content validation at any prior HEAD; the fixtures had copied the same typo so every prior lane stayed green. The corrected magic + the corrected fixtures ride this batch (RED run `52119150673` failure #2 `testValidFontsPassBothLanes` was the exposure).
- **Surface:** NEW `modules/Asset/Infrastructure/Adapters/Validation/SafePackageInspector.php` (the two scan cores over ONE positioned-read closure — the file lane opens the handle once, closes it in `finally`; bounded reads only: the EOCD tail ≤ 65,557 bytes, positioned count-bounded records). `BasicAssetValidator` gains the third constructor param `SafePackageInspector $inspector = new SafePackageInspector()` (PHP 8.1 new-in-initializers — every existing instantiation site unchanged) + the deep-gate dispatch after the magic/FourCC match on both content lanes. `AssetRules`: the three caps `MAX_ARCHIVE_ENTRIES = 1024`, `MAX_ARCHIVE_UNCOMPRESSED_BYTES = 1073741824` (1 GiB), `MAX_ARCHIVE_COMPRESSION_RATIO = 100` (NEEDS_REVIEW, the PRD-silent posture). ZERO command-layer surface change: a deep rejection flows the EXISTING `validated → rejected` machine path with the typed violations as the recorded reason (non-ready + recoverable; the original package stays private in the quarantine root).
- **Fixture migration (the lane-strengthening precedent, M03's UploadObjectHygiene lesson):** the 12-byte sfnt stub + 8-byte zip stub constants in 11 test files became REAL minimal structures (80-byte sfnt/OTTO with a `head` record, 116-byte WOFF, 64-byte WOFF2, 123-byte stored ZIP) — every existing assertion was constant-relative, so the migrated lanes stayed green pre-implementation (RED run proved exactly this).
- **Lanes (22 new):** `tests/unit/Modules/Asset/SafePackageProcessorTest.php` (21) — valid archive/fonts accepted (both lanes); traversal/absolute/drive/empty names, symlink/socket/chardev/blockdev/fifo modes, encrypted, methods 12/14/93, nested `.zip` (case-insensitive), ratio bomb (100000:1), aggregate bomb (1.2 GB declared), entry-count bomb (1025), the injected tight-caps lane, six malformed shapes, the spoofed-font body, five font-directory malformations, three WOFF + two WOFF2 header violations, determinism, and the bytes≡file drift-lock over the full material set. `tests/integration/Modules/Asset/SafePackageRejectionTest.php` (1) — the machine lane: a traversal ZIP walks Initiate→Complete→Process to a typed `AssetRejected` (validated→rejected, never ready, reason recorded, bytes quarantined/private) and the machine RECOVERS: a fresh session with valid material reaches ready under the private-master root.
- **Execution trail (CI sole executor — PHP is unavailable in the sandbox):** RED `ca67f2a` (run [52119150673](https://github.com/aqrorder-spec/fontmarket/actions/runs/52119150673) FAILED exactly as predicted — Tests 1983/9126, Errors 3 (the not-yet-implemented `SafePackageInspector` class-not-found in the tight-caps lane) + Failures 17 (the deep-gate rejection lanes failing against the magic-only validator, PLUS the 2 PromotionMetadataTest lanes + testValidFontsPassBothLanes exposing the woff2 magic typo) → GREEN `33f9e5f` (run [52120767085](https://github.com/aqrorder-spec/fontmarket/actions/runs/52120767085) **SUCCESS FIRST PASS — zero CI-feedback rounds**). Offline pre-push verification (the sandbox has no PHP): a Python evaluator byte-verified every fixture constant/literal + a full simulation of the inspector's exact scan algorithm ran all 55+ lanes green locally before the push.
- **GREEN evidence (run 52120767085 @ 33f9e5f):** main suite **Tests 1983 / 9284 assertions + 37 env-gated skips** (the 1961/9041 M04 baseline + this batch's 22 lanes); Security OK 260/834; MysqlConcurrency green; `migrations:gate` inventory/pre/post PASSED (manifest unchanged — zero schema paths, PK/FK audit N/A per the plan); composer audit exit 0; Vite built; the in-suite `harness:drill` PASSED. HARN-09 lane: run `52120766992` success.
- **S3-M05 acceptance (work order §5):** extraction bounded and path-safe ✓ (every verdict from the central directory BEFORE any extraction — zero inflation); font content validated beyond extension/MIME ✓ (the table-directory parse + the `head` requirement); original master/source remains private ✓ (the machine lane asserts the quarantine root + the private-master promotion); processing deterministic and observable ✓ (the determinism lane + the typed reason recorded on the session row); no production credentials required ✓.
- Boundary proof: HARN-01..08 production surfaces untouched; zero schema paths; no composer changes; the M06 preview derivative, M07 CDN/CORS, M08 buyer filename stay their own lanes.
- Disposition: **S3-M05 agent-side CLOSED (CI-GREEN, first pass). Next checkpoint: S3-M06 — WOFF2 preview derivative (AST-S3-09). The release gate REMAINS OPEN (owner register §7, all `PENDING_PRODUCTION_VERIFICATION`).**

## 16. S3-M06 batch closure — the WOFF2 preview derivative (2026-12-27)

**Batch ASSET-S3-G** (work order §5 S3-M06; plan `docs/plans/2026-12-27-asset-s3-m06-woff2-preview-derivative.md`; baseline = the S3-M05 closure `3e002e9`, CI `52121931305` + harn09 `52121931367` green, verified first-hand via the GitHub API).

- **Addresses AST-S3-09:** the WOFF2 preview derivative is now a DISTINCT derived asset — persisted linkage + facts, never the master, never endangered by a preview failure.
- **Surface (13 new + wiring):** the FIRST S3-wave schema path — migration `2026-12-27-143000_CreateAssetPreviewDerivatives` (`asset_preview_derivatives`: type-matched non-null FK `asset_version_id → asset_versions.id` (house RESTRICT), UNIQUE `(asset_version_id, kind)` — one row per version per kind, the idempotent-regeneration key; status generated|unavailable|disabled; object_key/checksum/size/MIME/reason nullable facts). Domain: `PreviewDerivativeStatus` + `AssetPreviewDerivative` + the repository interface (insert/update/findForVersion/findVersionIdsNeedingPreview — ONE new interface, zero existing-interface churn) + `FontToolchainInterface` (the pinned-tool seam — "select/pin maintained font toolchain and license" is the OWNER decision per the work order) + `PreviewPolicy` VO. Application: `GeneratePreviewDerivative` — the idempotent pipeline: read-only master materialization (the S3-M03 bounded seam, `releaseLocalPath` in `finally`) → toolchain subset → **the S3-M05 DEEP GATE over the output** (a garbage output is never stored) → `MAX_PREVIEW_BYTES` ceiling (never an unbounded ferry) → store under `derived/` (`ObjectKey::forFinal(DERIVED)` — never private-master/) → row persisted with linkage/checksum/size/MIME. Infrastructure: `Woff2SubsetToolchain` (null default = every default posture incl. CI → `ToolchainUnavailable`; a pinned binary runs escapeshellarg'd) + the database repository (insert stamps created_at; update stamps updated_at — the unavailable→generated RECOVERY keeps the same row; the NOT-EXISTS ready-versions selection) + the model. Presentation: `asset:generate-previews` (bounded 25/run, per-status operator summary) + hourly Tasks wiring; Services/DatabaseProvider factories.
- **The failure matrix holds by construction:** toolchain absent/broken, output rejected by the deep gate, output over the ceiling, storage write failure → the SAME row records `unavailable` + reason; a later healthy run RECOVERS the same row to `generated`; the policy-disabled posture records `disabled` with NO object; the master row/object/readiness are never at stake on any path.
- **Policy posture:** `AssetRules::PREVIEW_BINARY_ENABLED = false` (the conservative default — the pipeline is INERT until the owner pins a toolchain AND approves the S3-M07 delivery surface; static specimens are the alternative) + `PREVIEW_TOOLCHAIN_BINARY = null` + `MAX_PREVIEW_BYTES = 5 MiB` + `PREVIEW_DERIVATIVE_KIND` (NEEDS_REVIEW, the PRD-silent posture).
- **Atomic manifest resync (the S3-M02 matrix-learning, now 4 surfaces):** `MigrationsGateCommand` EXPECTED_TABLES 72→73; `scripts/database/schema-contract.json` (expected_tables 73, required_columns 62 tables/607 columns, PK 62, FK 98, unique 59, migration_files + the git blob fingerprint 39); `tests/run-schema-contract-fixtures.php` count assertions; `tests/architecture/MigrationInventoryTest` 38→39 module migrations; `Table::truncateMaster` gains the child table. PK/FK audit (rule #6): BIGINT UNSIGNED type-matched (the DB-FK-002 lesson), non-null, house RESTRICT, reversible, both engines proven by the matrix run.
- **Lanes (11 new):** `PreviewDerivativeTest` (7, unit) — a generated derivative is a distinct derived asset (kind/linkage/checksum/size/MIME persisted, the object under derived/ ≠ the master key, byte-identical storage, the audit row); idempotence (the second run returns the SAME row, no second object); the unavailable→generated recovery on the SAME row; the failure matrix (a toolchain failure/garbage output NEVER touches the master — row unavailable, no object, master bytes unchanged); the unconfigured default toolchain ('not configured'); the disabled policy (row disabled, no object). `PreviewDerivativeRepositoryTest` (4, integration over the SQLite lane) — the migration round-trip (created_at stamped); the unique rejecting duplicates; the ready-without-derivative selection (covered skipped, non-ready never selected); the recovery update. Support doubles: `FakePreviewDerivativeRepository` + `FakeWoff2Toolchain` ('valid' writes a REAL minimal 64-byte WOFF2, 'fail' throws, 'garbage' writes magic-matched garbage the deep gate rejects).
- **Execution trail (CI sole executor):** RED `0b04ea5` (run [52123645987](https://github.com/aqrorder-spec/fontmarket/actions/runs/52123645987) FAILED — the suite build aborted at `FakeWoff2Toolchain.php:18` on the missing `FontToolchainInterface`, the predicted absence shape) → GREEN `ca1579b` (run 52124392272: Tests 1994/9331, Errors 2 + Failures 2 — three lane-side root causes: the architecture inventory count hardcoded 38, CI4's DataCaster refusing null for the cast `size_bytes` field masking the unique lane, and my `insert([...], true)` shortcut colliding version rows) → `57a2930` **GREEN** (run [52125062260](https://github.com/aqrorder-spec/fontmarket/actions/runs/52125062260) — Tests 1994 / 9337 + 37 skips; Security 260/834; MysqlConcurrency green; `migrations:gate` inventory/pre/post PASSED on the 73-table manifest; composer audit 0; Vite built). **Schema Contract Matrix run [52124392229](https://github.com/aqrorder-spec/fontmarket/actions/runs/52124392229) PASSED (MySQL 8.4 + MariaDB 11.4 — the new table's exact column/FK/unique contract on BOTH engines).** HARN-09 lane green.
- **S3-M06 acceptance (work order §5):** preview is a distinct derived asset ✓ (the derived/ root + the persisted linkage/facts); master remains private and unreachable from preview route ✓ (the M05/M06 lanes: the derivative key is NEVER the master's; the preview route does not exist yet — S3-M07); browser integration renders WOFF2 — **owner-side toolchain lane** (no font toolchain exists in CI by design; the pinned-binary seam + the env-gated posture recorded); policy can disable binary preview ✓ (the DISABLED lane); parent linkage, checksum, MIME, size persisted ✓.
- Disposition: **S3-M06 agent-side CLOSED (CI-GREEN after 1 feedback round). Next checkpoint: S3-M07 — CDN/CORS preview delivery (AST-S3-03 + AST-S3-09 delivery). The release gate REMAINS OPEN (owner register §7, all `PENDING_PRODUCTION_VERIFICATION`).**

## 17. S3-M07 batch closure — CDN/CORS preview delivery + the cross-field policy (2026-12-27)

**Batch ASSET-S3-H** (work order §5 S3-M07; plan `docs/plans/2026-12-27-asset-s3-m07-cdn-cors-preview-delivery.md`; baseline = the S3-M06 closure `4a71272`, CI `52126163110` green).

- **Addresses AST-S3-03 (P1) + the AST-S3-09 delivery half.** AST-S3-03 closes at the intent boundary: `AssetRules::KIND_FINAL_CLASSES` — ONE server-side kind→class map (the private kinds → private-master ONLY; the display kinds → public|derived); `InitiateUploadSession` enforces it up front — unknown kinds and out-of-map classes reject with `InvalidArgumentException` BEFORE any session row or staging key exists. The paid-master-as-public combination can no longer be INTENDED. The P1 finding is closed agent-side.
- **The PUBLIC preview route:** `GET /preview/{opaqueId}.woff2` → `PreviewController::serve`. The allowlist is STRUCTURAL — only a GENERATED `asset_preview_derivatives` row whose `object_key` is exactly `derived/{id}.woff2` resolves; a master, a source ZIP, a quarantined object, unavailable/disabled rows, and unknown ids are all fail-closed 404s (no master is reachable through the preview path by construction of the ledger). The bytes stream through the S3-M03 bounded seam (readToStream into php://temp at the S3-M06 preview ceiling) — never a whole-body read; missing/oversized = 404, never a crash.
- **The delivery policy (`PreviewDeliveryPolicy`):** `Content-Type: font/woff2` + `Cache-Control: public, max-age=31536000, immutable` (the content-addressed public derivative only — the master's private posture untouched) + CORS: the `Access-Control-Allow-Origin` echo ONLY for env-configured origins (`ASSET.PREVIEW_CORS_ORIGINS`, comma-separated; default DENY-ALL — no wildcard, no credentials; the framework's preset Cache-Control is removed first so exactly ONE policy rides the wire).
- **CDN topology (work order §3.3):** the Cloudflare direction preserved, Option B default documented — the topology CHANGE is the owner's approval gate (PG-S3 register); no frontend credentials; the real-CDN CORS/cache behavior is owner-side (`PENDING_PRODUCTION_VERIFICATION`).
- **Lanes (32 new):** `CrossFieldPolicyTest` (18 — the full valid matrix + the invalid combinations + unknown kinds, each asserting no session row leaks); `PreviewDeliveryPolicyTest` (6 — the deny-all default, the exact-match echo, the no-Origin silence, the cache/MIME facts, the env parse); `PreviewDeliveryTest` (8, feature — the approved 200 with font/woff2 + the immutable cache + byte-identical wire bytes + Content-Length; the allowed-origin echo; the disallowed-origin silence; the four structural 404s: unknown, unavailable, disabled, master-shaped).
- **Execution trail (CI sole executor):** RED `7841b94` (run [52127381968](https://github.com/aqrorder-spec/fontmarket/actions/runs/52127381968) FAILED — the class-absent fatals + the missing-route 404s, the predicted shapes) → GREEN `348d924` (run 52127471434: 73 errors — the unqualified `AssetRules` reference cascading through every upload lane, plus the 23-24-char test ids tripping the adapter's key guard) → `1cc73ce` (run 52128625846: the missing `FeatureTestTrait`) → `075636a` (run 52129635907: the CI4 placeholder vocabulary — `(:alphanum)` not `(:alphanumeric)`; the tearDown abort leaking rows and POISONING QuarantineRejectPathTest's first-row assertion — cross-test leakage surfaced as a regression) → `e2e2d09` (run 52131222263: WRITABLEPATH undefined on the test bootstrap + the doubled Cache-Control — CI4 PRE-SETS it and setHeader APPENDS) → `55e9169` (run 52132350940: **the TestResponse::getBody() trap — it forwards through DOMParser::getBody() = DOMDocument::saveHTML(), a DOM-NORMALIZED serialization; the wire body was never wrapped, the READING path was**) → **GREEN `336ba28` (run [52134402637](https://github.com/aqrorder-spec/fontmarket/actions/runs/52134402637) — Tests 2025 / 9405 + 37 skips; Security 260/834; MysqlConcurrency green; migrations:gate PASSED (zero schema paths this batch — PK/FK N/A); composer audit 0; Vite built.** HARN-09 lane green.
- **S3-M07 acceptance (work order §5):** preview delivery allowlisted server-side ✓ (the structural ledger); no master reachable through the preview path ✓ (the master-shaped-id lane + the by-construction root separation); MIME/CORS/cache headers asserted ✓; CDN topology documented, owner approval pending ✓ (the register item); no frontend credentials ✓. The allowed-origin BROWSER load is the same-origin app fetch in CI + the CDN-origin case owner-side.
- Disposition: **S3-M07 agent-side CLOSED (CI-GREEN after 6 feedback rounds — the richest learning trail of the wave). Next checkpoint: S3-M08 — buyer download metadata + filename (AST-S3-08). The release gate REMAINS OPEN (owner register §7).**
