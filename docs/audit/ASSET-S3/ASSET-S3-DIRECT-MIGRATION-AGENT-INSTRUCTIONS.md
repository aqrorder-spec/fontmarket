# ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS

**Status:** Test-first implementation plan\
**Repository:** `aqrorder-spec/fontmarket`\
**Audit baseline:** `09ce5c8eed855b1abfc1ae087ae1528582077f2e`\
**Scope:** Asset + Delivery object storage, direct-to-S3 upload, font
processing, preview delivery, buyer downloads.

> **Execution boundary:** Do not commit, push, deploy, perform
> production writes, or request production credentials unless separately
> authorized. Use local/mock S3 credentials only.

## 0. Mission and non-negotiable boundaries

Migrate the creator upload flow from PHP-proxied binary uploads to
direct-to-S3 uploads, then verify, seal, scan, process, and promote
objects safely. Add a separate font-preview derivative pipeline and
preserve private buyer downloads.

The implementation must not: - Reopen, alter, weaken, or edit HARN-01
through HARN-08. - Redesign Asset or Delivery domain contracts. -
Replace ADR-0022 or ADR-0037 without an approved ADR. - Rebuild the
existing S3 adapter simply because local Compose uses MinIO. - Store
permanent master font files on the VPS. - Use ZIP as the storefront
preview format. - Change payment, order, license, payout, or entitlement
rules. - Request AWS, Cloudflare, payment, bank, or other production
credentials. - Run production writes, deployment, bucket-policy changes,
or destructive tests. - Commit or push without explicit authorization.

### Baseline interpretation

At the audited baseline, AWS S3 support already exists through
`S3SigV4Adapter`, selected by the existing storage-adapter
configuration. ADR-0022 identifies AWS S3 as a provider. MinIO is a
local S3-compatible test endpoint, not proof that production is designed
around MinIO. HARN-09 is a Compose/MinIO healthcheck proof, not live AWS
S3 verification. Main CI #223 and HARN-09 #30 were reported successful,
but do not establish live AWS integration.

The audited upload path still routes file bytes through PHP:
`InitiateUploadSession` does not wire `presignUpload()` into creator
upload; `CompleteUploadSession` reads the complete file with
`file_get_contents()` and passes a binary string to storage. Re-check
current HEAD and implementation before acting; if code has changed,
document the delta and revalidate findings.

## 1. Contracts to freeze before coding

Add characterization tests before implementation. These are invariants,
not redesign targets.

### 1.1 Asset lifecycle and identity

-   Object keys remain opaque and server-generated.
-   Asset versions remain immutable once `ready`.
-   A version cannot become `ready` before required validation and
    malware scanning succeed.
-   Upload-session state transitions retain existing compare-and-swap
    (CAS) semantics.
-   Expired, failed, mismatched, or unverified uploads never become
    ready.
-   Preserve Asset IDs, version identity, repository boundaries, and
    domain state meanings.
-   Keep staging/quarantine, private masters, and derived preview
    objects distinct.

### 1.2 Visibility and access

Preserve existing `AssetVisibility` values: `public`, `private-master`,
`quarantine-staging`, `derived`. Do not treat `derived` as automatically
public.

  -----------------------------------------------------------------------
  Asset purpose                       Required policy
  ----------------------------------- -----------------------------------
  Original font/master                Private; never served by preview
                                      route

  Source bundle/ZIP                   Private

  Buyer download artifact             Private; entitlement required

  Upload staging                      Quarantine; not deliverable

  Generated WOFF2 preview             Derived; only delivered under
                                      explicit preview policy

  Listing/specimen image              Derived or public-approved
                                      according to product policy
  -----------------------------------------------------------------------

Enforce this mapping server-side. Never trust browser-supplied
`visibility`, `asset_class`, `kind`, MIME, bucket, or object key as
authorization.

### 1.3 Delivery authorization

-   Preserve entitlement checks before issuing private download URLs.
-   Missing, revoked, expired, or invalid entitlement means no private
    URL.
-   Never persist a presigned URL as a durable grant.
-   Treat signed URLs as short-lived bearer capabilities; redact URL
    query strings from logs.
-   Preserve grant, redemption, audit, rate/size guard, and failure
    semantics.
-   No public fallback when private signing fails.

### 1.4 Integrity and consistency

-   Preserve SHA-256 and object-size verification.
-   Any mismatch fails closed and cannot transition to ready.
-   DB failure, promotion failure, scan failure, or cleanup failure must
    not silently produce ready-but-missing objects.
-   Preserve ADR-0037 distributed-consistency remediation; extend only
    for a proven new gap.
-   Cleanup remains idempotent and retryable.

### 1.5 Read before modifying

-   `docs/ADR/ADR-0007-object-storage-interface.md`
-   `docs/ADR/ADR-0022-s3-sigv4-adapter.md`
-   `docs/ADR/ADR-0037-asset-s3-distributed-consistency-remediation.md`
-   `docs/plans/2026-12-25-asset-s3-distributed-consistency-remediation.md`
-   `docs/audit/EXTERNAL-INTEGRATION-PLAN.md`

Audit paths included: -
`modules/Asset/Application/Commands/InitiateUploadSession.php` -
`modules/Asset/Application/Commands/CompleteUploadSession.php` -
`modules/Asset/Presentation/CreatorAssetsController.php` -
`modules/Asset/Domain/Enums/AssetVisibility.php` -
`modules/Asset/Config/AssetRules.php` - `S3SigV4Adapter`, its HTTP
transport, `ProcessUploadSession`, validators/scanners, and Delivery
redemption/download code.

## 2. Findings to address

Use these finding IDs in test names, PR descriptions, and checkpoint
reports.

### P1 --- implementation gates

**AST-S3-01 --- Upload is proxied through PHP.**\
`InitiateUploadSession` creates a session/staging key but does not issue
a presigned upload capability. Creator upload goes through PHP.
`CompleteUploadSession` reads the whole file into memory and calls
storage with a binary string; transport uses string
body/`CURLOPT_POSTFIELDS`.\
**Required:** browser direct PUT/POST to server-generated staging key;
backend verifies HEAD, size, checksum, owner, and session before
accepting.

**AST-S3-02 --- Final object metadata may remain
`application/octet-stream`.**\
Staging uses generic MIME; processing later discovers validated MIME,
but promotion does not explicitly replace S3 metadata. S3 CopyObject
defaults to copying source metadata unless replacement is requested.\
**Required:** metadata-aware promotion with validated `Content-Type`,
safe `Content-Disposition`, and intentional `Cache-Control`.

**AST-S3-03 --- No proven cross-field visibility policy.**\
Upload intent accepts separate `asset_class` and `kind`; audit did not
prove all combinations prevent a paid master being exposed.\
**Required:** one server-side policy maps trusted purpose/class to
allowed visibility and delivery. Invalid combinations fail closed.

**AST-S3-04 --- Presigned upload URL can be reused until expiry.**\
This is a design gate for the new direct-upload flow, not a claim that
the current creator route already exposes it. Reusing a presigned URL
for the same key can replace the object.\
**Required:** verify staging object, then seal the exact verified bytes
to an immutable quarantine key (or use an equivalent
version-ID/conditional-copy design). Process only the sealed key. Clean
staging asynchronously.

### P2 --- resilience and delivery

**AST-S3-05/06 --- Memory-heavy validation/scanning.**\
`localReadablePath()` retrieves full object bytes before writing a temp
file; processing also performs full-body reads.\
**Required:** stream-to-file/file-backed validation and scanning; avoid
repeated string allocations.

**AST-S3-07 --- Orphan cleanup is best-effort.**\
Audit did not confirm durable retry work for every failed delete.\
**Required:** outbox/retryable cleanup jobs and periodic reconciliation
for expired staging objects and DB/object mismatches.

**AST-S3-08 --- Generic buyer download filename/metadata.**\
Audited response used generic filename such as `fontmarket-grant.bin`;
signed GET did not set response `Content-Disposition`.\
**Required:** safe persisted or deterministically derived filename,
attachment disposition, correct MIME, entitlement unchanged.

**AST-S3-09 --- No verified font preview pipeline.**\
Inspected Asset/Delivery paths did not prove a complete WOFF2 subset
generation and preview delivery flow. `derived` does not imply public
delivery.\
**Required:** separate derivative pipeline; preview assets must never be
confused with paid masters.

## 3. Target architecture

``` text
Creator Browser
  | 1. create upload intent (metadata, expected size/checksum)
  v
Asset API -- 2. create session + opaque staging key
  |       -- 3. return short-lived presigned PUT/POST
  v
Browser -------------------------------> S3 staging object
  | 4. completion request                    |
  v                                          |
Asset API: HEAD + owner/session/size/checksum verification
  | 5. seal exact bytes to immutable quarantine key
  v
Sealed quarantine object
  | 6. worker streams to bounded temporary workspace
  |    - malware scan
  |    - magic/MIME/font validation
  |    - safe ZIP extraction
  |    - metadata extraction
  |    - WOFF2 preview subset generation
  v
Private master/source object + separate derived preview object
  | 7. metadata-aware promotion and DB state transition
  v
Asset version ready only after required steps succeed

Storefront -> approved preview WOFF2/specimen through CDN
Buyer -> entitlement check -> short-lived signed GET -> private master/package
```

### 3.1 Storage placement

Do not keep permanent masters on VPS. VPS/worker disk is bounded
temporary workspace only.

  -------------------------------------------------------------------------
  Artifact                Storage                   Public?
  ----------------------- ------------------------- -----------------------
  Original font master    Private S3                No

  Original ZIP/source     Private S3                No
  bundle                                            

  Buyer download package  Private S3                No; signed URL after
                                                    entitlement

  Staging/sealed          Private S3 quarantine     No
  quarantine              prefix                    

  WOFF2 preview subset    Derived object            Only if policy approves

  Static specimen         Derived/public-approved   If approved
  PNG/WebP/SVG                                      
  -------------------------------------------------------------------------

ZIP is a package/download format, not a browser font format. Do not make
it the storefront preview source.

### 3.2 Font preview

1.  Extract and validate package in isolated worker workspace.
2.  Parse font metadata and validate actual content, not just
    extension/MIME.
3.  Generate bounded WOFF2 subset for preview glyph coverage.
4.  Store as a separate immutable derived asset with checksum, size,
    MIME, parent linkage, and preview policy.
5.  Serve through CDN/controlled preview route with correct CORS and
    MIME.
6.  Never expose the original master through preview URL.

WOFF2 subset is not anti-piracy: browser-renderable font bytes can
generally be retrieved. If license forbids exposing binary font, use
static raster/SVG specimens.

Example only:

``` css
@font-face {
  font-family: "FontmarketPreview";
  src: url("https://cdn.example.com/font-previews/immutable-id.woff2")
    format("woff2");
  font-weight: 100 900;
  font-style: normal;
  font-display: swap;
}
.product-preview { font-family: "FontmarketPreview", sans-serif; }
```

Use `Content-Type: font/woff2`; configure CORS for intended storefront
origins.

### 3.3 CDN/bucket decision

Preserve the existing Cloudflare CDN direction unless owner approves a
change. Do not silently switch to CloudFront.

-   **Option A: private S3 bucket + CloudFront OAC.** One private
    bucket; CloudFront OAC accesses S3; preview path behavior is public
    only for approved derivatives; private downloads use signed/private
    behavior. Requires owner approval because it changes current CDN
    choice.
-   **Option B: Cloudflare + separated private master and preview
    origin/bucket.** Private master bucket has Block Public Access;
    preview origin contains only approved derivatives. Current adapter
    was audited as globally configured for a bucket, so multi-bucket
    support must not be assumed. If separate buckets are chosen,
    implement explicit storage locator/bucket resolution and tests;
    never take bucket from client input.

Default: preserve Cloudflare and existing bucket assumptions. Document
topology before coding. Ask owner only if safe implementation requires a
topology decision.

### 3.4 Object metadata

Set explicitly on final objects: - `Content-Type`: server-validated. -
`Content-Disposition`: inline only for approved preview; attachment for
buyer downloads. - `Cache-Control`: immutable long cache only for
immutable/content-addressed public derivatives; private/conservative for
private objects. - Required lifecycle tags/metadata without secrets or
personal data.

For S3 copy promotion, explicitly replace metadata
(e.g. `MetadataDirective=REPLACE` or equivalent). Ensure SigV4 canonical
request covers exact headers/query parameters sent.

## 4. Implementation rules

1.  Test first: add failing tests before production changes.
2.  One checkpoint/vertical slice at a time.
3.  Do not replace storage abstractions unless necessary; document the
    limitation.
4.  Browser supplies intent only; backend controls key, bucket,
    visibility, MIME, and destination.
5.  Ready versions reference immutable objects.
6.  Fail closed on verification, checksum, scan, entitlement, signing,
    and policy errors.
7.  Bound upload, extraction, file count, timeout, disk, memory, and
    concurrency.
8.  Redact signed URLs, auth headers, secrets, and private object query
    strings.
9.  Preserve existing API response contracts or explicitly version
    breaking changes.
10. Use local MinIO/S3-compatible services and fake credentials.
11. Local tests do not close production configuration gaps.
12. Do not modify HARN-01--08 harness tests, fixtures, assertions, or
    configuration.

## 5. TDD checkpoints

Implement in order. Do not proceed while a checkpoint's acceptance
criteria are unmet.

### S3-M01 --- Freeze Asset/Delivery contracts

**Purpose:** protect HARN-01--08 and ADR-0037.\
**Tasks:** read ADRs/plan; inventory commands, controllers, repositories
and public interfaces; add characterization tests for upload session
lifecycle, ready-state rules, visibility, checksum, entitlement, grant
redemption, cleanup idempotency; record existing HARN commands/results
without editing harnesses.

**Tests:** incomplete session cannot become ready; checksum mismatch
fails closed; no entitlement means no private URL; ready version locator
remains immutable.

**Acceptance** - \[ \] Contract tests pass against unchanged
implementation. - \[ \] HARN-01--08 files/configuration unchanged. - \[
\] ADR-0037 consistency tests remain green. - \[ \] Protected interfaces
and transitions documented. - \[ \] No production credentials requested.

### S3-M02 --- Direct presigned upload and immutable sealing

**Addresses:** AST-S3-01, AST-S3-04.\
**Tasks:** wire existing `presignUpload()` into upload intent; bind
capability to server-generated opaque staging key, method, expiry,
required headers; validate owner/session/size; browser uploads directly
to S3; completion performs HEAD and checksum/size verification; seal
verified object to a new immutable quarantine key; process only sealed
key; enqueue staging cleanup. Never accept client bucket/final key.

Illustrative response (adapt to existing API conventions):

``` json
{
  "session_id": "opaque-session-id",
  "upload": {
    "method": "PUT",
    "url": "https://storage.example/...",
    "expires_at": "2026-12-27T12:00:00Z",
    "required_headers": { "Content-Type": "application/octet-stream" }
  },
  "constraints": { "max_bytes": 52428800, "checksum_algorithm": "SHA256" }
}
```

Illustrative browser flow:

``` ts
const intent = await api.createUploadIntent({
  filename, size: file.size, checksum: sha256Hex, assetClass: "font-file",
});
const response = await fetch(intent.upload.url, {
  method: intent.upload.method,
  headers: intent.upload.required_headers,
  body: file,
});
if (!response.ok) throw new Error("Direct upload failed");
await api.completeUploadSession(intent.session_id);
```

**Tests:** capability bound to session/key and expiry;
expired/wrong-owner session rejected; missing object, size mismatch,
checksum mismatch fail closed; reuse URL after sealing cannot mutate
sealed bytes; processor never reads mutable staging key; PHP does not
proxy binary; API compatibility retained or versioned.

**Acceptance** - \[ \] Creator flow uses `presignUpload()`. - \[ \]
Binary bypasses PHP application memory. - \[ \] Completion verifies
existence, size, checksum. - \[ \] Exact verified bytes sealed before
scan. - \[ \] Reusable staging URL cannot mutate accepted bytes. - \[ \]
Signed URLs absent from DB and logs. - \[ \] Existing CAS/state
contracts unchanged.

### S3-M03 --- Streaming and bounded processing

**Addresses:** AST-S3-05/06.\
**Tasks:** add backward-compatible stream/file read API; adapt scanner,
MIME/signature validator, and checksum calculation to paths/streams; use
bounded temporary workspace; cleanup in `finally` and recover after
crash; enforce max size before download/extraction.

Illustrative interface:

``` php
interface ObjectStorage
{
    public function head(ObjectKey $key): StoredObjectMetadata;
    /** Streams object bytes to a caller-owned writable stream. */
    public function readToStream(ObjectKey $key, $destination): void;
    public function downloadToFile(
        ObjectKey $key,
        TemporaryWorkspace $workspace
    ): LocalObjectFile;
}
```

Use project conventions; exact names are not mandatory.

**Tests:** large object avoids whole-body `get()`; stream failure cleans
temp files; scanner failure leaves non-ready; size guard before
download/extraction; stream checksum matches; concurrency limits
enforced.

**Acceptance** - \[ \] Main processing path is stream/file-based. - \[
\] No unbounded full-object string allocation in processing. - \[ \]
Temp files cleaned/recovered on success, failure, and crash. - \[ \]
Checksum/scanner/ready-state contracts preserved.

### S3-M04 --- Metadata-aware promotion

**Addresses:** AST-S3-02.\
**Tasks:** extend copy/promotion options to accept validated metadata;
use metadata replacement; include metadata directive/headers in SigV4
canonicalization; set validated MIME, safe disposition, cache policy;
keep promotion idempotent.

Illustrative call:

``` php
$storage->copy(
    source: $sealedQuarantineKey,
    destination: $immutableFinalKey,
    options: new CopyObjectOptions(
        metadataDirective: MetadataDirective::REPLACE,
        contentType: $validatedMime,
        contentDisposition: $safeDisposition,
        cacheControl: $cachePolicy,
    ),
);
```

**Tests:** promoted master MIME correct; WOFF2 MIME is `font/woff2`;
copy includes metadata replacement; SigV4 canonical request matches wire
request; promotion failure does not mark ready; retry does not create
mutable conflicts.

**Acceptance** - \[ \] Final S3 metadata matches validated DB
metadata. - \[ \] Known MIME is not left as
`application/octet-stream`. - \[ \] Local S3-compatible copy behavior
tested. - \[ \] SigV4 canonicalization tested. - \[ \] Ready only after
successful promotion and verification.

### S3-M05 --- Safe font package processor

**Addresses:** foundation for AST-S3-09.\
**Tasks:** worker processes font files and ZIP packages in isolated
bounded workspace; inspect magic/signature; parse font metadata; reject
unsafe ZIP entries; never execute archive files; preserve original
package privately.

Reject ZIP path traversal, absolute/drive paths, symlinks/special files
unless explicitly supported, zip bombs/high compression ratios,
excessive entry count/total extracted bytes/nesting, malformed/encrypted
archives unless explicitly supported, and nested archives unless bounded
and allowed.

Illustrative guard (pseudocode; use robust canonical path validation,
not string checks alone):

``` php
foreach ($archiveEntries as $entry) {
    $path = normalizeArchivePath($entry->name());
    if ($path === '' || isAbsolutePath($path) ||
        escapesExtractionRoot($path) || $entry->isSymlink() ||
        $entry->isSpecialFile()) {
        throw UnsafeArchiveEntry::forName($entry->name());
    }
    $totalBytes += $entry->uncompressedSize();
    if ($totalBytes > $limits->maxExtractedBytes ||
        $entry->compressionRatio() > $limits->maxCompressionRatio) {
        throw ArchiveLimitExceeded::forEntry($entry->name());
    }
}
```

**Tests:** valid supported fonts accepted; MIME spoof/invalid payload
rejected; traversal/absolute path/symlink/bomb/file-count/size rejected;
original package remains private; timeout/failure leaves asset non-ready
and recoverable.

**Acceptance** - \[ \] Extraction is bounded and path-safe. - \[ \] Font
content validated beyond extension/MIME. - \[ \] Original master/source
remains private. - \[ \] Processing deterministic and observable. - \[
\] No production credentials required.

### S3-M06 --- WOFF2 preview derivative

**Addresses:** AST-S3-09.\
**Tasks:** select/pin maintained font toolchain and license; define
preview glyph coverage; generate WOFF2 subset separately from master and
buyer package; store as immutable derived asset with parent/master
relationship, checksum, size, MIME, and policy; support license/policy
disabling binary previews and using static specimens.

**Tests:** valid WOFF2 output and MIME; preview key differs from master;
preview cannot point to master; deterministic/versioned output;
unsupported fonts report preview-unavailable; binary preview can be
disabled.

**Acceptance** - \[ \] Preview is a distinct derived asset. - \[ \]
Master remains private and unreachable from preview route. - \[ \]
Browser integration test renders WOFF2. - \[ \] Policy can disable
binary preview. - \[ \] Parent linkage, checksum, MIME, size persisted.

### S3-M07 --- CDN preview delivery and CORS

**Addresses:** AST-S3-03, AST-S3-09.\
**Tasks:** dedicated preview policy/route/origin; allow only approved
derived preview assets; deny masters, source ZIPs, and buyer downloads;
configure `font/woff2`, CORS, cache policy; preserve Cloudflare by
default; do not expose origin credentials in frontend.

**Tests:** approved preview returns correct MIME/CORS; private master
and ZIP denied; unknown/unapproved derivative denied; immutable cache
headers correct; allowed-origin browser load succeeds and
disallowed-origin policy is enforced.

**Acceptance** - \[ \] Preview delivery allowlisted server-side. - \[ \]
No master is reachable through preview path/CDN. - \[ \] MIME, CORS,
cache headers asserted. - \[ \] CDN topology documented and
owner-approved. - \[ \] No frontend credentials.

### S3-M08 --- Buyer download metadata and filename

**Addresses:** AST-S3-08.\
**Tasks:** safe filename from trusted product/version metadata or
sanitized server-generated value; signed GET response overrides for
attachment disposition and correct MIME; entitlement before signing;
short expiry; URL not persisted/logged; redact proxy/analytics logs;
preserve grant redemption.

Illustrative headers:

``` text
Content-Disposition: attachment; filename="font-family-regular.zip"
Content-Type: application/zip
Cache-Control: private, no-store
```

Use standards-compliant Unicode filename encoding; prevent CR/LF/header
injection.

**Tests:** entitled buyer receives signed attachment URL;
absent/revoked/expired entitlement gets none; malicious filename
normalized; URL not persisted/logged; redemption remains idempotent.

**Acceptance** - \[ \] Meaningful safe filename. - \[ \] Correct content
type/disposition. - \[ \] Entitlement checks unchanged and tested. - \[
\] Signed URL ephemeral, short-lived, redacted. - \[ \] No public
fallback.

### S3-M09 --- Durable orphan cleanup and reconciliation

**Addresses:** AST-S3-07.\
**Tasks:** failed deletes create durable retry work (prefer existing
outbox/job pattern); bounded exponential backoff, terminal/dead-letter
state, operator visibility; idempotent delete; reconcile expired
staging, abandoned sessions, missing objects for ready versions, and
unreferenced sealed objects; use grace period; never delete referenced
ready object because of transient DB failure.

**Tests:** delete failure creates retry; retry closes record; duplicate
event safe; expired staging cleaned after grace period; referenced ready
object never deleted; missing object for ready row alerts; crash between
promotion and DB update is recoverable.

**Acceptance** - \[ \] Cleanup failure durable/retryable. - \[ \]
Reconciliation covers staging, sealed, final, and DB references. - \[ \]
Cleanup idempotent and race-safe. - \[ \] No critical best-effort-only
delete path. - \[ \] Logs/alerts contain no signed URLs or secrets.

### S3-M10 --- Local S3 integration proof and production-gap register

**Tasks:** run local MinIO/S3-compatible integration tests with fake
credentials; test signed PUT, HEAD, checksum, copy with metadata
replacement, signed GET response overrides, delete/retry; run
Asset/Delivery suites and HARN-01--08 regression commands; record
service version, environment, command, result, artifacts; create
production-gap register.

Production-only checks to defer: AWS IAM/bucket policy, Block Public
Access, real CORS, Cloudflare origin/cache rules,
lifecycle/versioning/replication, production performance/cost,
account-level security review.

Each gap records: ID, description, risk, trigger, owner role, exact
acceptance evidence, status `PENDING_PRODUCTION_VERIFICATION`.

**Acceptance** - \[ \] Local S3-compatible integration suite passes. -
\[ \] Asset/Delivery and HARN-01--08 regressions pass. - \[ \]
HARN-01--08 untouched and closed. - \[ \] Production gaps explicitly
pending, never falsely passed. - \[ \] No production credentials
requested or used. - \[ \] No production write or deployment.

## 6. Consolidated test matrix

  ---------------------------------------------------------------------------------
  ID                Scenario             Expected result          Checkpoint
  ----------------- -------------------- ------------------------ -----------------
  T-S3-001          Valid upload intent  Capability bound to      M02
                                         opaque session/key       

  T-S3-002          Expired              Completion rejected      M02
                    capability/session                            

  T-S3-003          Wrong owner/session  Completion rejected      M02

  T-S3-004          Missing staging      Not ready; actionable    M02
                    object               failure                  

  T-S3-005          Size mismatch        Not ready; cleanup       M02
                                         queued                   

  T-S3-006          SHA-256 mismatch     Fail closed              M02

  T-S3-007          Reuse URL after      Sealed bytes unchanged   M02
                    sealing                                       

  T-S3-008          Large creator upload PHP does not proxy body  M02

  T-S3-009          Large object         Stream/file-based,       M03
                    validation           bounded memory           

  T-S3-010          Scanner failure      Version remains          M03/M05
                                         non-ready                

  T-S3-011          Temp workspace crash Cleanup/recovery works   M03

  T-S3-012          Copy promotion       Metadata replacement     M04
                                         explicit                 

  T-S3-013          Font/WOFF2 MIME      Correct validated MIME   M04

  T-S3-014          SigV4 metadata       Canonical request        M04
                    headers              matches wire request     

  T-S3-015          ZIP traversal        Rejected                 M05

  T-S3-016          ZIP bomb/size        Rejected within limits   M05
                    overflow                                      

  T-S3-017          ZIP symlink/special  Rejected unless          M05
                    file                 supported                

  T-S3-018          Spoofed font         Content validation       M05
                    MIME/extension       rejects                  

  T-S3-019          Valid preview        Separate WOFF2           M06
                                         derivative               

  T-S3-020          Preview/master       Preview cannot return    M06/M07
                    separation           master                   

  T-S3-021          Binary preview       Static specimen path     M06/M07
                    disabled                                      

  T-S3-022          Allowed-origin font  CORS/MIME permit browser M07
                    request              load                     

  T-S3-023          Disallowed-origin    Policy denies            M07
                    request                                       

  T-S3-024          Private asset via    Denied                   M07
                    preview route                                 

  T-S3-025          Entitled buyer       Signed attachment URL    M08
                    download                                      

  T-S3-026          No/revoked           No signed URL            M08
                    entitlement                                   

  T-S3-027          Malicious filename   Safe normalized filename M08

  T-S3-028          Delete failure       Durable retry record     M09

  T-S3-029          Duplicate cleanup    Idempotent               M09
                    event                                         

  T-S3-030          Referenced ready     Never deleted            M09
                    object                                        

  T-S3-031          Orphan sealed object Detected; cleaned after  M09
                                         grace                    

  T-S3-032          DB/object crash      Repaired or safely       M09
                    window               flagged                  

  T-S3-033          Local S3 end-to-end  Upload/process/deliver   M10
                                         passes                   

  T-S3-034          HARN-01--08          Green and unchanged      M01/M10
                    regression                                    

  T-S3-035          Production-only      Marked pending           M10
                    configuration                                 
  ---------------------------------------------------------------------------------

## 7. Security and operational requirements

### Presigned URLs

-   Treat as bearer secrets; short expiry and narrow scope.
-   Never log full URL/query string or signed headers.
-   Never persist in DB, queue payload, analytics, exceptions, or audit
    events.
-   Generate unique opaque staging keys server-side.
-   Seal before processing.

### Upload/archive limits

Configure and test max upload bytes, object count, extracted bytes,
archive entries, compression ratio, nesting depth, worker
CPU/memory/time, temp disk quota, scanner timeout, and retry behavior.
Enforce on server.

### Observability

Emit structured events for intent, verification, sealing, scan,
processing, derivative creation, promotion, cleanup, retry,
reconciliation, and download authorization. Use opaque IDs. Never log
credentials, signed URLs, auth headers, raw content, or private object
query strings.

### Failure behavior

  -----------------------------------------------------------------------
  Failure                             Required behavior
  ----------------------------------- -----------------------------------
  Presign failure                     No capability; safe retry/failure
                                      state

  Expired upload                      Completion rejected

  Missing object                      Not ready

  Size/checksum mismatch              Not ready; cleanup/reconciliation
                                      queued

  Seal/copy failure                   Not ready; retryable

  Scan failure                        Not ready

  Font parser failure                 Master remains private

  Preview generation failure          Preview unavailable; master remains
                                      safe

  Metadata promotion failure          Not ready

  DB commit after object write fails  Reconciliation recovers safely

  Cleanup failure                     Durable retry

  Entitlement failure                 No private URL

  Signing failure                     Fail closed; no public fallback
  -----------------------------------------------------------------------

## 8. Agent execution protocol

For every checkpoint: 1. Read relevant ADR, plan, implementation, and
tests. 2. Verify HEAD and working tree. 3. Write a concise plan and
expected file list. 4. Add failing tests first; capture expected
failure. 5. Implement smallest change. 6. Run targeted tests, then
module suite. 7. Run repository static analysis, formatting, and
security checks. 8. Run HARN-01--08 regression commands without
modifying harnesses. 9. Inspect diff for protected-area changes. 10.
Update checkpoint report and production-gap register. 11. Stop if a
contract conflict, schema migration, CDN topology change, or breaking
API change is required.

Checkpoint report template:

``` md
## S3-M0X — <title>
- Baseline HEAD:
- Working tree:
- Finding IDs:
- Contracts protected:
- Tests added:
- Tests run:
- Result:
- Files changed:
- Migration/config changes:
- HARN-01–08 integrity:
- Production-only gaps:
- Risks/follow-up:
- Commit/push/deploy: NOT PERFORMED unless authorized
```

Stop and report if current code no longer matches a finding; a fix
requires editing HARN-01--08; Asset/Delivery public contracts must
change; new bucket/CDN topology is required; immutable locators/ready
versions must be rewritten; production credentials are needed; a test
could mutate production; or a proposal weakens entitlement, checksum,
scan, visibility, or immutability.

## 9. Definition of done

-   [ ] S3-M01--M10 acceptance criteria satisfied or explicitly split
    into approved follow-up work.
-   [ ] Direct upload wired; PHP no longer buffers upload body.
-   [ ] Verified bytes sealed immutably before processing.
-   [ ] Streaming/file-based large-object processing.
-   [ ] Correct final metadata and SigV4 tests.
-   [ ] Bounded, safe font package processing.
-   [ ] Separate WOFF2 preview derivative; no master exposure.
-   [ ] Explicit preview MIME/CORS/cache policy.
-   [ ] Buyer downloads preserve entitlement and safe attachment
    metadata.
-   [ ] Durable cleanup/reconciliation.
-   [ ] Local integration and Asset/Delivery tests pass.
-   [ ] HARN-01--08 unchanged and green.
-   [ ] Production-only checks remain pending until authorized owner
    verification.
-   [ ] No production credentials requested or used.
-   [ ] No deployment, production write, commit, or push without
    authorization.

**Locally implementation-complete is not production-verified.**
AWS/Cloudflare account-level checks remain pending until an authorized
owner performs and records them.

## 10. References

### Repository sources at audit baseline

-   [ADR-0007 --- Object Storage
    Interface](https://github.com/aqrorder-spec/fontmarket/blob/09ce5c8eed855b1abfc1ae087ae1528582077f2e/docs/ADR/ADR-0007-object-storage-interface.md)
-   [ADR-0022 --- S3 SigV4
    Adapter](https://github.com/aqrorder-spec/fontmarket/blob/09ce5c8eed855b1abfc1ae087ae1528582077f2e/docs/ADR/ADR-0022-s3-sigv4-adapter.md)
-   [ADR-0037 --- Asset/S3 Distributed Consistency
    Remediation](https://github.com/aqrorder-spec/fontmarket/blob/09ce5c8eed855b1abfc1ae087ae1528582077f2e/docs/ADR/ADR-0037-asset-s3-distributed-consistency-remediation.md)
-   [InitiateUploadSession](https://github.com/aqrorder-spec/fontmarket/blob/09ce5c8eed855b1abfc1ae087ae1528582077f2e/modules/Asset/Application/Commands/InitiateUploadSession.php)
-   [CompleteUploadSession](https://github.com/aqrorder-spec/fontmarket/blob/09ce5c8eed855b1abfc1ae087ae1528582077f2e/modules/Asset/Application/Commands/CompleteUploadSession.php)
-   [CreatorAssetsController](https://github.com/aqrorder-spec/fontmarket/blob/09ce5c8eed855b1abfc1ae087ae1528582077f2e/modules/Asset/Presentation/CreatorAssetsController.php)
-   [AssetVisibility](https://github.com/aqrorder-spec/fontmarket/blob/09ce5c8eed855b1abfc1ae087ae1528582077f2e/modules/Asset/Domain/Enums/AssetVisibility.php)
-   [AssetRules](https://github.com/aqrorder-spec/fontmarket/blob/09ce5c8eed855b1abfc1ae087ae1528582077f2e/modules/Asset/Config/AssetRules.php)

### External technical references

-   [MDN ---
    `@font-face`](https://developer.mozilla.org/en-US/docs/Web/CSS/@font-face)
-   [AWS --- S3
    CORS](https://docs.aws.amazon.com/AmazonS3/latest/userguide/cors.html)
-   [AWS --- Presigned
    URLs](https://docs.aws.amazon.com/AmazonS3/latest/userguide/using-presigned-url.html)
-   [AWS ---
    CopyObject](https://docs.aws.amazon.com/AmazonS3/latest/API/API_CopyObject.html)
-   [AWS --- Object
    metadata](https://docs.aws.amazon.com/AmazonS3/latest/userguide/UsingMetadata.html)
-   [AWS --- Object
    integrity/checksums](https://docs.aws.amazon.com/AmazonS3/latest/userguide/checking-object-integrity.html)
-   [AWS --- CloudFront private
    content](https://docs.aws.amazon.com/AmazonCloudFront/latest/DeveloperGuide/PrivateContent.html)

## 11. Final instruction to implementation agent

Treat this document as a constrained migration plan, not permission to
redesign the platform.

**Protect HARN-01--08. Preserve Asset/Delivery contracts. Keep masters
private. Implement direct upload with immutable sealing. Generate
separate preview derivatives. Prove every checkpoint with tests. Use
local/mock credentials only. Record production gaps honestly. Stop
before any unapproved contract, topology, or production change.**
