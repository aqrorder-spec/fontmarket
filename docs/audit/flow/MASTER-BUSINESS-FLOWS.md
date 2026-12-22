# FontMarket — Master Business Flow & Production Readiness Map

> Repository baseline reviewed: `aqrorder-spec/fontmarket`, branch `main`, commit `24c1842d6e67fba9823aaf8fce1759e07bd54a97` (2026-12-22).
> Product source: `docs/PRD-v2.2.md` (Draft for Product & Engineering Review, updated 2026-12-18).
> Scope: documentation/audit blueprint. This package does not modify application code or claim that unverified flows are implemented.

## 1. Audit purpose

Map the complete marketplace lifecycle and every bounded context, including storefront visitor activity, account, creator operations, catalog CRUD, search, pagination, cart/checkout, payment, entitlement, download, finance, promotions, engagement, analytics, notification, admin, and settings.

Each flow must be validated against:
1. Actor and permission.
2. Input validation and domain invariants.
3. Read/write ownership and tenant boundary.
4. Database transaction and concurrency behavior.
5. State transition and idempotency.
6. Domain event/outbox and post-commit effects.
7. Audit trail and privacy-safe logs.
8. Failure/retry/compensation behavior.
9. Feature/integration/unit tests and CI evidence.

## 2. Repository module inventory

The current `modules/` directory contains 18 modules:

| Module | Primary responsibility | Main actors |
|---|---|---|
| Identity | Registration, login, sessions, verification, profile, password recovery, access context | Visitor, Buyer, Creator, Admin |
| Creator | Creator application, public store profile, creator lifecycle | Buyer, Creator, Moderator, Admin |
| Catalog | Font family, styles, metadata, taxonomy, pricing, product lifecycle, public catalog | Creator, Buyer, Moderator, Admin |
| Asset | Upload sessions, file validation/scanning, private/public object storage | Creator, Worker, Moderator |
| Search | Search indexing, query, facets, sorting, relevance | Visitor, Buyer |
| Cart | Cart items, license selection, quantity/price snapshot inputs | Buyer |
| Checkout | Quote/validation, order initiation, payment handoff | Buyer |
| Order | Order lifecycle, item snapshots, buyer/finance order queries | Buyer, Finance, Admin |
| Payment | Payment intent, gateway adapter, webhook verification, refund adapter | Buyer, Gateway, Finance |
| License | License options, entitlements, rights and download authorization | Buyer, Worker, Finance |
| Delivery | Download grants, limits, signed URL issuance, download history | Buyer, Worker |
| Finance | Ledger, commission, creator payable, payout, refund accounting | Creator, Finance, Admin |
| Promotion | Coupons, eligibility, redemption and campaign rules | Buyer, Admin |
| Engagement | Wishlist, reviews/ratings, creator follow/collections where enabled | Buyer, Creator, Moderator |
| Analytics | Event ingestion, aggregation, dashboards and reports | Creator, Finance, Admin |
| Notification | Email/in-app notifications, templates, outbox processing | All actors, Worker |
| Admin | User operations, moderation surfaces, audit, operational controls | Moderator, Support, Finance, Admin |
| Settings | Platform configuration, dynamic settings, safe environment configuration | Admin |

**Boundary rule:** the table above is an inventory of current code modules, not proof that every capability is complete. Use PRD and requirement traceability to classify each behavior as MUST/SHOULD/MAY/TBD and implementation state.

## 3. System context flow

```mermaid
flowchart TD
  V[Visitor] --> SF[Storefront]
  B[Buyer] --> SF
  C[Creator] --> CD[Creator Dashboard]
  M[Moderator] --> AD[Admin Operations]
  F[Finance Operator] --> AD
  A[Administrator] --> AD
  SF --> ID[Identity / Actor Context]
  SF --> SR[Search & Catalog Queries]
  SF --> EN[Engagement]
  SF --> CA[Cart]
  CA --> CH[Checkout]
  CH --> OR[Order]
  CH --> PA[Payment Gateway]
  PA --> WH[Verified Webhook]
  WH --> OR
  WH --> LI[License / Entitlement]
  WH --> FI[Finance Ledger]
  LI --> DE[Delivery]
  DE --> AS[Private Asset Storage]
  CD --> CR[Creator]
  CR --> CAT[Catalog CRUD]
  CAT --> AS
  CAT --> MOD[Moderation]
  MOD --> CAT
  OR --> NO[Notification]
  CAT --> SE[Search Index]
  OR --> AN[Analytics]
  SF --> AN
  FI --> AN
  AD --> ST[Settings]
  AD --> AU[Audit Log]
  ID --> AU
  CAT --> OB[Transactional Outbox]
  OR --> OB
  FI --> OB
  OB --> NO
  OB --> SE
  OB --> AN
```

## 4. Canonical request/write/read pipelines

### 4.1 Write / command pipeline

```mermaid
flowchart TD
  R[HTTP request] --> F[CSRF / rate limit / session filters]
  F --> AC[Build ActorContext once]
  AC --> V[Validate input and normalize]
  V --> P{Permission allowed?}
  P -- No --> D[403 / deny by default]
  P -- Yes --> O{Object ownership valid?}
  O -- No --> X[404 or 403 by policy]
  O -- Yes --> U[Application command handler]
  U --> I[Domain invariants and state transition]
  I --> T[DB transaction]
  T --> W[Persist aggregate + audit + outbox]
  W --> C[Commit]
  C --> Q[Post-commit queue processing]
  Q --> N[Notification / Search / Analytics]
  C --> VM[Response / redirect / flash]
  I --> E[Validation or transition error]
  T --> ROL[Rollback]
```

### 4.2 Read / query pipeline

```mermaid
flowchart TD
  R[HTTP GET] --> F[Filters and ActorContext]
  F --> V[Validate query params]
  V --> P[Apply permission and ownership scope]
  P --> Q[Query service / read model]
  Q --> S[Search/filter/sort]
  S --> PG[Pagination + stable ordering]
  PG --> DB[(Database / Search index)]
  DB --> DTO[DTO / ViewModel]
  DTO --> UI[Render view or JSON]
  UI --> ACT[Optional client activity beacon]
  ACT --> EV[Analytics event ingestion]
```

### 4.3 Common CRUD contract

For every resource, test the following where the operation is supported:
- **Create:** valid payload, missing required fields, duplicate/unique conflict, unauthorized actor, ownership spoofing, transactional rollback.
- **Read:** public/private visibility, owner scope, admin permission, deleted/archived state, field-level privacy.
- **Update:** allowed fields only, optimistic concurrency/version, invalid transition, cross-owner IDOR, audit history.
- **Delete:** prefer archive/soft-delete for business records; verify dependent references, retention, restore policy, and audit.
- **List:** filter allowlist, sort allowlist, stable pagination, page boundaries, empty results, large page-size cap, permission scope.
- **Bulk actions:** partial failure policy, transaction boundaries, idempotency, audit per item, maximum batch size.

Do not force CRUD where the domain is append-only or state-machine based. Payment events, ledger entries, audit logs, and download records generally require immutable history rather than arbitrary update/delete.

## 5. Storefront visitor activity flow

```mermaid
flowchart TD
  V[Visitor lands on storefront] --> CONS[Consent/privacy policy check]
  CONS --> PAGE[Render page: home/category/search/product]
  PAGE --> IMP[Record eligible impression]
  IMP --> ACT{User activity}
  ACT -->|Search| SEARCH[Search query + filters]
  ACT -->|Open product| PDP[Product detail]
  ACT -->|Change specimen| SPEC[Specimen interaction]
  ACT -->|Wishlist/follow| ENG[Engagement action; auth as required]
  ACT -->|Add to cart| CART[Cart command; auth policy]
  ACT -->|Exit / navigation| END[Session/page lifecycle]
  SEARCH --> RESULT[Search result impressions]
  RESULT --> CLICK[Product click]
  CLICK --> PDP
  PDP --> SPEC
  PDP --> CART
  CART --> CHECK[Checkout]
  CHECK --> PAID[Verified paid order]
  IMP --> EVT[Event collector]
  SEARCH --> EVT
  RESULT --> EVT
  CLICK --> EVT
  SPEC --> EVT
  ENG --> EVT
  CART --> EVT
  CHECK --> EVT
  PAID --> EVT
  EVT --> DEDUP[Validate schema, deduplicate, rate limit]
  DEDUP --> STORE[Persist minimal event]
  STORE --> AGG[Async aggregation]
  AGG --> DASH[Creator / Admin / Finance analytics]
```

### Activity event taxonomy (baseline proposal; confirm against existing Analytics contracts)

| Event | Trigger | Required dimensions | Privacy/safety |
|---|---|---|---|
| `page_view` | Eligible storefront page rendered | page type, route key, anonymous/session key, timestamp | No raw email/name; consent policy applies |
| `search_submitted` | Search form submitted | normalized query or privacy-safe query representation, filters, result count | Bound length; avoid sensitive query retention |
| `search_result_impression` | Result item visible/returned | search request ID, product ID, position | Deduplicate by request/product |
| `product_view` | Product detail opened | product ID, creator ID, referrer class | Exclude private/draft products |
| `specimen_interaction` | Text/size/style control changed | product ID, control type | Do not transmit specimen text unless approved |
| `wishlist_added/removed` | Buyer changes wishlist | buyer ID, product ID | Authenticated, owner-scoped |
| `creator_followed/unfollowed` | Follow action | follower ID, creator ID | Authenticated, owner-scoped |
| `add_to_cart` | Cart item accepted | cart ID, product/license option, quantity | Revalidate price server-side |
| `checkout_started` | Checkout initiated | checkout/order reference, item count | No payment credentials |
| `payment_succeeded` | Verified provider event | order/payment reference, amount/currency | Only after signature and amount verification |
| `download_granted` | Download grant issued | entitlement ID, asset version | Never log signed URL/object key |

Events above are an audit design baseline, not a claim that all event names currently exist. Map to the actual Analytics module event schema before implementation.

## 6. Pagination and listing contract

Every list page in storefront, creator dashboard, and admin must use the same explicit contract, while retaining domain-specific authorization.

```mermaid
flowchart TD
  REQ[GET list endpoint] --> PARSE[Parse page/per_page or cursor]
  PARSE --> VALID{Valid and within limits?}
  VALID -- No --> ERR[422 validation error or safe defaults]
  VALID -- Yes --> SCOPE[Apply actor permission + ownership scope]
  SCOPE --> FILTER[Allowlisted filters]
  FILTER --> SORT[Allowlisted sort + deterministic tie-breaker]
  SORT --> COUNT[Count strategy if required]
  COUNT --> FETCH[Fetch page window]
  FETCH --> META[Build pagination metadata]
  META --> RESP[Return items + meta + links]
  RESP --> UI[Render controls]
  UI --> NEXT[Next / Previous / page jump]
  NEXT --> REQ
```

### Pagination acceptance checklist
- Default page size and maximum page size are explicit and tested.
- Page number is integer >= 1; `per_page` is clamped or rejected consistently.
- Sorting uses allowlisted fields only; always add a stable unique tie-breaker (e.g. `created_at DESC, id DESC`).
- Filters are validated and applied before pagination.
- Authorization/ownership predicates are applied before count and fetch; no metadata leaks across tenants/creators.
- Empty result returns empty collection and consistent metadata, not an exception.
- Out-of-range page behavior is consistent (empty page or redirect policy documented).
- Count query is not run unnecessarily for cursor-based high-volume lists.
- Cursor tokens are opaque, signed/validated if exposed, and bound to filter/sort context.
- Query plans/indexes are reviewed for high-volume lists.
- UI preserves filters/sort when moving pages and when returning from detail.
- Tests cover page 1, middle, last, beyond-last, empty, invalid, max page size, sort tie, filter + pagination, ownership isolation.

## 7. Module-by-module flowcharts

### 7.1 Identity

```mermaid
flowchart TD
  U[Visitor] --> REG[Register]
  REG --> VAL[Validate email/password]
  VAL --> DUP{Account exists?}
  DUP -- Yes --> SAFE[Generic response]
  DUP -- No --> CREATE[Create buyer identity + profile]
  CREATE --> TOKEN[Issue verification token]
  TOKEN --> EMAIL[Queue verification email]
  EMAIL --> VERIFY[Open verification link]
  VERIFY --> CHECK[Validate token, expiry, single use]
  CHECK --> ACTIVE[Mark verified]
  U --> LOGIN[Login]
  LOGIN --> AUTH[Shield credential/session check]
  AUTH --> MFA{Privileged MFA required?}
  MFA -- Yes --> MFAOK[Verify second factor]
  MFA -- No --> SESSION[Regenerate session]
  MFAOK --> SESSION
  SESSION --> AC[ActorContext + permission snapshot]
  AC --> APP[Account/profile operations]
  APP --> AUD[Audit sensitive changes]
  U --> RESET[Forgot/reset password]
  RESET --> RT[Single-use expiring token]
  RT --> CHANGE[Hash new password + invalidate sessions/tokens]
```

CRUD coverage: account profile create/read/update; password/session operations; role assignment is privileged command, not generic CRUD; identity deletion/deactivation requires retention policy. Tests: registration/login, email verification, reset password, session invalidation, privilege escalation denial, token expiry/replay, profile IDOR, rate limits.

### 7.2 Creator

```mermaid
flowchart TD
  BUYER[Buyer account] --> APPLY[Submit creator application]
  APPLY --> VALID[Validate required application data]
  VALID --> QUEUE[Moderation queue]
  QUEUE --> REVIEW[Moderator review]
  REVIEW --> DEC{Decision}
  DEC -->|Approve| GROUP[Grant creator capability]
  DEC -->|Reject| REJECT[Store reason + notify]
  DEC -->|Need changes| REV[Request revision]
  GROUP --> STORE[Create/manage public store profile]
  STORE --> EDIT[Update store profile]
  EDIT --> AUD[Audit + invalidate public cache]
  STORE --> STATUS[Active / suspended / closed policy]
```

CRUD coverage: application create/read-own/update-before-submit; moderator read/decide; store profile create/read/update; suspend/reactivate privileged state transition. Verify one user may be buyer and creator; approval changes capability, not identity. Payout profile belongs to Finance boundary, with Creator only reading own status.

### 7.3 Catalog

```mermaid
flowchart TD
  C[Creator] --> NEW[Create font family/product draft]
  NEW --> META[Edit metadata, styles, taxonomy, tags]
  META --> PRICE[Set license options and pricing]
  PRICE --> ASSET[Attach ready preview/master assets]
  ASSET --> SUBMIT[Submit for review]
  SUBMIT --> GATE[Validate completeness + scan status]
  GATE --> MOD[Moderator review]
  MOD --> DEC{Decision}
  DEC -->|Approve| APPROVED[Approved]
  DEC -->|Reject| REJECTED[Rejected with reason]
  DEC -->|Changes requested| CHANGES[Return to creator]
  APPROVED --> PUBLISH[Publish if all gates pass]
  PUBLISH --> INDEX[Search index + storefront cache]
  PUBLISH --> EVENT[ProductPublished event]
  EVENT --> ANALYTICS[Analytics / notification]
  C --> ARCHIVE[Archive own product]
  ARCHIVE --> CHECK[Check order/license references]
```

CRUD coverage: product/family, styles, metadata, taxonomy values, tags, license options, pricing, collection curation; moderation state transitions; archive/restore policy. Never mutate historic order snapshots when price/license changes. Ensure only owner can edit; public query only published products. Test draft visibility, style ordering, duplicate slug, pricing validation, submission gate, moderation decisions, publication indexing, archive references, concurrent updates.

### 7.4 Asset

```mermaid
flowchart TD
  C[Creator requests upload] --> INTENT[Create upload session + opaque key]
  INTENT --> PUT[Upload to quarantine/private storage]
  PUT --> VERIFY[Verify size, extension, MIME magic, checksum]
  VERIFY --> SCAN[Malware/font validation scanner]
  SCAN --> PASS{Scan passed?}
  PASS -->|No| QUAR[Keep quarantined / reject / alert]
  PASS -->|Yes| READY[Mark asset ready]
  READY --> LINK[Attach to product/version]
  LINK --> PUBLISH[Only approved assets can be public/used]
  READY --> RETAIN[Lifecycle/retention policy]
```

CRUD coverage: upload intent create/read/status; asset metadata update under allowed lifecycle; deletion/retention controlled by references and legal policy. No-op scanner must never be treated as production pass. Test invalid magic bytes, oversize, checksum mismatch, scan timeout/failure, duplicate callbacks, unauthorized object key, orphan cleanup, storage outage, and private bucket access.

### 7.5 Search

```mermaid
flowchart TD
  PUB[Product published/updated/archived] --> OUT[Outbox event]
  OUT --> IDX[Idempotent indexer]
  IDX --> DOC[Search document upsert/delete]
  VIS[Visitor query] --> NORMAL[Normalize query + validate facets]
  NORMAL --> FILTER[Published/visible scope + taxonomy/price filters]
  FILTER --> RANK[Relevance + allowlisted sort]
  RANK --> PAGE[Pagination]
  PAGE --> RESULTS[Results + facets + zero-result state]
  RESULTS --> EVT[Search analytics event]
```

CRUD coverage: query/read and index document upsert/delete/rebuild (system operations). Search index is derived data; database remains source of truth. Test index lag, retry, duplicate event, deletion, unpublished exclusion, filter combinations, stable sort, pagination and zero results.

### 7.6 Cart

```mermaid
flowchart TD
  B[Buyer] --> ADD[Add product/license option]
  ADD --> CHECK[Validate published product + selectable option]
  CHECK --> UPSERT[Create/update cart item]
  UPSERT --> VIEW[View cart]
  VIEW --> CHANGE[Change/remove item]
  CHANGE --> REPRICE[Recalculate from current server data]
  REPRICE --> CART[Updated cart summary]
  CART --> CHECKOUT[Proceed to checkout]
```

CRUD coverage: cart create/read; item add/update/remove; clear cart. Validate owner, product availability, license option, quantity constraints, duplicate item behavior, price changes, stale cart, and concurrent updates. Never trust browser price/discount totals.

### 7.7 Checkout

```mermaid
flowchart TD
  B[Buyer] --> START[Start checkout]
  START --> AUTH[Require buyer/auth policy]
  AUTH --> CART[Load own cart]
  CART --> VALID[Revalidate product, license, stock/availability, coupon]
  VALID --> QUOTE[Calculate immutable quote]
  QUOTE --> DEC{Quote valid?}
  DEC -->|No| ERR[Return actionable validation]
  DEC -->|Yes| TX[Transaction: create order + item snapshots + payment intent]
  TX --> COMMIT[Commit]
  COMMIT --> GATEWAY[Create gateway payment session]
  GATEWAY --> RESP[Return payment instructions]
  GATEWAY --> FAIL[Mark retryable/failed safely; reconcile]
```

CRUD coverage: checkout is a command workflow, not generic CRUD. Ensure duplicate submit idempotency, immutable item snapshots, server-side totals, currency decision, coupon constraints, gateway timeout recovery, and no duplicate order on retry.

### 7.8 Order

```mermaid
flowchart TD
  PAY[Verified payment success] --> TRANS[Order transition pending -> paid]
  TRANS --> ENT[Request entitlement issuance]
  ENT --> NOTIFY[Order confirmation]
  B[Buyer] --> LIST[Read own orders]
  LIST --> DETAIL[Read order detail + item snapshots]
  FIN[Finance/Admin] --> MON[Authorized all-order monitoring]
  MON --> REF[Refund/dispute case]
  REF --> POLICY[Apply approved refund policy]
  POLICY --> STATE[Record order/refund state]
```

CRUD coverage: order create via Checkout; read-own; finance/admin read-any; state changes only via commands; no arbitrary order edit/delete. Test order owner isolation, duplicate payment events, invalid transitions, historical snapshots, refunds and reconciliation.

### 7.9 Payment

```mermaid
flowchart TD
  CH[Checkout creates payment intent] --> GW[Gateway adapter]
  GW --> WAIT[Pending payment]
  PROVIDER[Provider webhook] --> SIG[Verify signature + provider event + amount + currency]
  SIG --> VALID{Valid and new event?}
  VALID -->|No| REJECT[Reject/record safely; alert suspicious]
  VALID -->|Yes| IDEM[Idempotency guard]
  IDEM --> TX[Atomic payment/order/ledger/entitlement transition]
  TX --> OUT[Outbox event]
  OUT --> ACK[Return provider acknowledgement]
  WAIT --> RECON[Scheduled reconciliation]
  RECON --> COMPARE[Compare provider transaction with local state]
```

CRUD coverage: payment intent create/read; provider events append-only; refund command; reconciliation. Do not update/delete webhook history. Verify signature, amount, currency, provider transaction identity, replay, out-of-order event, duplicate event, provider timeout, reconciliation mismatch and refund idempotency. Real provider sandbox evidence is separate from FakeGateway tests.

### 7.10 License

```mermaid
flowchart TD
  PAID[Order paid] --> ISSUE[Issue entitlement per order item]
  ISSUE --> RULE[Bind buyer, product/version, license option, order]
  RULE --> ACTIVE[Active entitlement]
  BUYER[Buyer] --> LIB[Purchase library]
  LIB --> CHECK[Check entitlement status and scope]
  CHECK --> DOWNLOAD[Request delivery grant]
  REFUND[Approved refund/revocation policy] --> REVOKE[Adjust entitlement state]
```

CRUD coverage: license option management belongs Catalog; entitlement issuance/read/revocation is controlled state transition. Test one entitlement per eligible order item, duplicate issuance, buyer/product scope, historical license snapshot, revoked/expired state, refund effects. Legal/license taxonomy and refund-revocation rules remain owner decisions where marked TBD.

### 7.11 Delivery

```mermaid
flowchart TD
  B[Buyer requests download] --> AUTH[Authenticate + actor context]
  AUTH --> ENT[Verify entitlement and order]
  ENT --> LIMIT[Check rate/limit/risk policy]
  LIMIT --> ASSET[Resolve allowed ready asset version]
  ASSET --> GRANT[Create short-lived download grant]
  GRANT --> URL[Mint signed URL at request time]
  URL --> LOG[Record grant/download event]
  ENT --> DENY[Reject unauthorized/revoked access]
```

CRUD coverage: download grant create/read history; no user-controlled update/delete of access records. Test expired entitlement, wrong buyer, private object URL leakage, URL TTL, replay/limits, missing asset, storage outage and audit redaction.

### 7.12 Finance

```mermaid
flowchart TD
  PAID[Paid order] --> LEDGER[Append immutable ledger entries]
  LEDGER --> FEE[Apply approved commission/fee rules]
  FEE --> PAYABLE[Compute creator payable]
  C[Creator] --> REQUEST[Request payout]
  REQUEST --> VALID[Validate balance, holds, identity, minimum]
  VALID --> QUEUE[Finance review/approval]
  QUEUE --> TRANSFER[Execute payout provider/manual transfer]
  TRANSFER --> RECON[Reconcile transfer]
  RECON --> SETTLE[Append settlement ledger entries]
  REFUND[Approved refund] --> REVERSAL[Append reversal/adjustment entries]
```

CRUD coverage: ledger append-only; statements/read models; payout request create/read-own; finance approve/reject/execute; refund adjustments. No arbitrary balance editing. Commission, payout schedule/minimum/hold, tax/withholding, currency and refund treatment are TBD until approved. Test ledger balance, double payout, concurrent requests, insufficient available balance, hold/reserve, refund reversal, provider mismatch and audit.

### 7.13 Promotion

```mermaid
flowchart TD
  A[Admin] --> CREATE[Create coupon/promotion]
  CREATE --> CONFIG[Set code, dates, scope, limits, rules]
  CONFIG --> ACTIVATE[Activate/deactivate]
  B[Buyer checkout] --> APPLY[Apply coupon]
  APPLY --> ELIG[Validate date, usage, buyer, product, minimum, stacking]
  ELIG --> DEC{Eligible?}
  DEC -->|No| ERROR[Return reason-safe error]
  DEC -->|Yes| RESERVE[Reserve/redeem atomically]
  RESERVE --> QUOTE[Recalculate checkout quote]
  QUOTE --> ORDER[Bind redemption to order]
```

CRUD coverage: admin create/read/update/activate/deactivate; redemption ledger append-only; expiry and usage counters concurrency-safe. Test invalid code, expired/not-started, per-user/global limit, race condition, rollback on failed checkout, refund behavior and permission. Campaign/referral/affiliate expansion only if PRD scope and decisions approve.

### 7.14 Engagement

```mermaid
flowchart TD
  B[Buyer] --> W[Wishlist add/remove/list]
  B --> F[Follow/unfollow creator]
  B --> R[Submit review/rating]
  R --> MOD[Moderation / eligibility checks]
  MOD --> DEC{Approved?}
  DEC -->|Yes| PUBLIC[Publish review]
  DEC -->|No| HIDE[Reject/hide with reason]
  PUBLIC --> AGG[Update rating aggregate]
```

CRUD coverage: wishlist item create/delete/read-own; follow relationship create/delete/read; review create/update-own if policy permits, moderation decision, report/hide. Validate purchase eligibility if required by policy; prevent duplicate reviews, spam, self-review and IDOR. Collections are included only where implemented/approved.

### 7.15 Analytics

```mermaid
flowchart TD
  SRC[Storefront / creator / commerce events] --> ING[Ingestion endpoint or outbox handler]
  ING --> VALID[Schema, permission, rate and privacy validation]
  VALID --> DEDUP[Idempotency/deduplication]
  DEDUP --> RAW[Append event record]
  RAW --> JOB[Async aggregation]
  JOB --> FACT[Daily/hourly aggregate tables]
  FACT --> QUERY[Scoped analytics query service]
  QUERY --> DASH[Creator dashboard / Admin / Finance]
  DASH --> EXPORT[Authorized export]
```

CRUD coverage: events append-only; aggregates are rebuildable derived data; dashboards read-only; export is audited. Define retention, attribution, timezone, bot filtering, consent, event schema version, aggregation lag and correction/rebuild strategy. Creator queries must be scoped to own products/store; finance metrics use finance permissions. Never expose buyer PII in creator analytics.

### 7.16 Notification

```mermaid
flowchart TD
  DOMAIN[Committed domain event] --> OUTBOX[Transactional outbox]
  OUTBOX --> WORKER[Outbox processor]
  WORKER --> PREF[Resolve recipient + preference]
  PREF --> TEMPLATE[Render approved template]
  TEMPLATE --> SEND[Email / in-app provider]
  SEND --> RESULT{Delivered?}
  RESULT -->|Yes| LOG[Record delivery result]
  RESULT -->|Retryable| RETRY[Retry with backoff]
  RESULT -->|Permanent| FAILED[Failed/dead-letter + alert]
```

CRUD coverage: template admin create/read/update/activate; notification read/mark-read; delivery logs append-only. Test idempotent event processing, duplicate suppression, template escaping, preference/consent, retry/backoff, permanent failure and secret/PII redaction.

### 7.17 Admin

```mermaid
flowchart TD
  STAFF[Privileged staff] --> AUTH[Login + MFA/re-auth policy]
  AUTH --> PERM[Resolve granular permission]
  PERM --> MENU[Admin module navigation]
  MENU --> USERS[User/role operations]
  MENU --> MOD[Creator/product moderation]
  MENU --> ORD[Order/payment monitoring]
  MENU --> FIN[Finance/payout/refund]
  MENU --> AUD[Audit log viewer]
  MENU --> OPS[Operational queues/health]
  USERS --> LOG[Audit every sensitive mutation]
  MOD --> LOG
  ORD --> LOG
  FIN --> LOG
  OPS --> LOG
```

CRUD coverage: admin read/list operations and narrowly scoped commands. User/role CRUD is privileged; do not provide generic role mutation without policy. Audit viewer is read-only and permission-gated. Test permission matrix, MFA posture, sensitive field masking, audit completeness, export authorization, admin IDOR and break-glass access.

### 7.18 Settings

```mermaid
flowchart TD
  A[Admin] --> OPEN[Open settings area]
  OPEN --> GROUP[Select settings group]
  GROUP --> READ[Read current effective config]
  READ --> EDIT[Edit allowlisted dynamic keys]
  EDIT --> VALID[Validate type, range, dependency]
  VALID --> SECRET{Secret or infrastructure config?}
  SECRET -->|Yes| ENV[Reject UI write; use secret manager/env deployment]
  SECRET -->|No| SAVE[Save versioned setting]
  SAVE --> AUD[Audit actor, before/after redacted]
  AUD --> CACHE[Invalidate relevant config/cache]
  CACHE --> EFFECT[Apply at safe boundary]
```

CRUD coverage: read/update allowlisted dynamic settings; create/delete only where schema permits. Secret credentials, payment keys, SMTP passwords, S3 keys, encryption keys and deployment-level config must not be exposed as ordinary dynamic settings. Test key allowlist, type/range validation, cache invalidation, rollback/version history, audit redaction, permission and environment override precedence.

## 8. Storefront page inventory and read-flow checklist

Map each actual route/view to one of these page families (do not assume a page exists without route/view evidence):
- Home / landing / featured collections.
- Category/taxonomy listing.
- Search results and zero-results.
- Product detail/specimen.
- Creator public store/profile.
- Wishlist/collection pages (if enabled).
- Cart.
- Checkout/payment return.
- Buyer account: profile, orders, purchase library, download history.
- Legal/help/content pages if present.

For each page record:
`route → controller → query service → data sources → authorization scope → pagination/filter/sort → cache key/invalidation → view model → activity event → tests`.

### Storefront acceptance criteria
- Public pages only return published/visible records.
- Product and creator slugs are canonical and unique.
- Filters and sort are allowlisted; query strings cannot inject SQL/order clauses.
- Pagination is deterministic and preserves filters.
- Product detail never exposes private master asset URL/object key.
- Specimen interaction cannot fetch or embed master font file unless explicit preview-safety policy allows it.
- Cache keys include relevant locale/currency/filters and never cross private user scopes.
- Page render is side-effect free; analytics beacon is separate and best-effort.
- Analytics failure must not break page rendering.
- Search, product view and conversion events have correlation/session identifiers with privacy controls.

## 9. Cross-module state transitions and consistency

| Trigger | Atomic local write | Post-commit event/effect | Failure/recovery |
|---|---|---|---|
| Creator approved | Creator status + identity capability grant under defined transaction/contract | Notification, audit | Retry-safe command; no duplicate capability |
| Product published | Catalog state + audit + outbox | Search index, storefront cache, notification, analytics | Rebuild index from source |
| Asset scan passed | Asset state transition | Attach/publish eligibility update | Fail closed; retry scanner |
| Checkout submitted | Order + item snapshots + payment intent | Gateway session creation | Idempotency key + reconciliation |
| Payment verified | Payment + order transition + entitlement + finance ledger per approved consistency design | Notification, analytics, delivery availability | Provider event idempotency + reconciliation |
| Refund approved | Refund record + payment state + ledger reversal + entitlement policy action | Notification, analytics | Provider reconciliation; compensating entries |
| Download granted | Grant/audit record | Analytics event | Retry only with grant idempotency; never expose private key |
| Coupon redeemed | Reservation/redemption + order binding | Analytics | Atomic usage limits; release on failed checkout |
| Setting updated | Versioned setting + audit | Cache invalidation/config refresh | Rollback to prior version |

Cross-module communication follows PRD/architecture contracts: do not directly query another module's model/table. Use application query contracts, command contracts, domain events and outbox.

## 10. Required test coverage by operation class

| Test class | Minimum scenarios |
|---|---|
| CRUD happy path | Create/read/update/archive for each mutable resource |
| Validation | Required, format, length, range, enum, duplicate, malformed ID |
| Authorization | Guest, buyer, owner, other owner, moderator, finance, admin |
| IDOR | Swap resource ID, nested ID, creator ID, order ID, asset key |
| State machine | Allowed, forbidden, stale, repeated, out-of-order transition |
| Transaction | Failure midway rolls back all local writes |
| Concurrency | Double submit, duplicate webhook, coupon limit race, payout race |
| Pagination | First/middle/last/empty/out-of-range/invalid/max size/stable tie |
| Filtering/sorting | Combined filters, invalid key, deterministic order |
| Events/outbox | Same transaction, retry, duplicate, dead-letter, replay |
| Cache | Correct scope, invalidation, stale data and no cross-user leak |
| Privacy | PII masking, consent, signed URL/token redaction |
| Integration | Real sandbox for gateway, object storage, SMTP and scanner where applicable |
| Performance | Production-like DB query plans, list query budgets, load test |

## 11. Requirement traceability and evidence labels

Use these evidence states consistently:
- `VERIFIED-CI`: test is present and latest relevant CI run passed.
- `TEST-PRESENT`: test exists, but latest CI evidence not confirmed.
- `CODE-ONLY`: implementation exists; no sufficient automated test evidence.
- `MANUAL-REQUIRED`: requires owner/staging/provider/operational validation.
- `MISSING`: required behavior has no implementation evidence.
- `TBD`: product/business decision is unresolved; do not invent behavior.
- `N/A`: requirement explicitly out of scope.

For every row in the companion CRUD matrix, add exact:
`PRD requirement ID | source path | handler/controller | domain policy/state | persistence | test path | latest CI run | evidence state | risk | acceptance criteria`.

## 12. Definition of done

A module is not production-ready merely because its CRUD screen works. It is complete only when:
1. All applicable requirements are traced.
2. All supported operations have flowcharts and operation matrix.
3. Every state mutation enforces permission and ownership.
4. Read/list endpoints have deterministic pagination and bounded filters.
5. Domain invariants and state transitions are tested.
6. Transactions, idempotency, retries and compensation are defined.
7. Audit/event/outbox behavior is verified.
8. Negative tests prove forbidden access is denied.
9. CI runs relevant feature/integration tests.
10. External integrations pass sandbox/staging verification.
11. Operational runbooks and owner sign-off are complete.
12. No unresolved P0 blocker remains; TBD decisions have explicit owner disposition.

## 13. Source caveats and open decisions

PRD v2.2 is marked Draft. It explicitly says TBD items must not be silently decided by developers/agents. The audit must preserve unresolved decisions in `docs/SDD_LEDGER.md` and map affected flows as blocked/TBD.

Subscription billing is explicitly out of MVP scope unless a separate approved product decision adds it. Do not add subscription CRUD or recurring payment flow to the baseline. Newsletter subscription, creator follow, and paid recurring membership are different concepts and must not be conflated.

The module inventory includes `Engagement`, but exact capabilities should be traced to PRD §6.11 and code; wishlist, reviews, creator follow and collections may have different release states. Similarly, Settings and Admin should be audited against actual route/controller/service and configuration contracts.

## 14. Files in this package

- `MASTER-BUSINESS-FLOWS.md`: system and module flowcharts.
- `MODULE-CRUD-AUDIT-MATRIX.csv`: module/resource/operation checklist and acceptance criteria.
- `FLOW-TEST-MATRIX.csv`: scenario-level test plan for CI and staging.
- `README.md`: how to use and update the audit package.
