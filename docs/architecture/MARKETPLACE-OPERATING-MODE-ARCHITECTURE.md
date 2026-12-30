# MARKETPLACE-OPERATING-MODE-ARCHITECTURE.md

**Project:** Fontmarket\
**Architecture:** Single Codebase · Shared Marketplace Domains ·
Capability-Based Configuration\
**Backend:** CodeIgniter 4, modular DDD, MySQL 8.4 / MariaDB\
**Priority:** P0 --- operating-model foundation\
**Audience:** Implementation agents, backend engineers, QA, security
reviewers

## 1. Architecture decision

Fontmarket MUST use one marketplace implementation with two registered
operating modes:

-   `SINGLE_VENDOR`
-   `MULTI_VENDOR`

The operating mode selects the business operating model. A code-defined
capability registry determines which optional business capabilities are
available. The same shared marketplace domains remain in place in both
modes.

**Non-negotiable rules**

1.  Do not build two marketplace implementations or fork shared domain
    modules.
2.  Operating mode and capabilities are resolved centrally.
3.  Capability availability is not authorization.
4.  Hiding a menu is not enforcement; application use cases and domain
    invariants must reject invalid operations.
5.  Disabling a capability never deletes historical data or silently
    rewrites ownership, balances, orders, licenses, entitlements, or
    financial records.
6.  Mode transitions require preflight, impact preview, approval, audit
    history, concurrency protection, postcondition checks, and a
    recovery plan.
7.  Never implement a mode transition as a direct update to
    `operating_mode`.
8.  Audit and CI must be credentialless: use mocks/local providers/test
    secrets. Production-only checks remain open gaps until verified.

### 1.1 Keep these concepts separate

  -----------------------------------------------------------------------
  Concept                             Responsibility
  ----------------------------------- -----------------------------------
  Operating mode                      Selects the operating model: single
                                      or multi vendor

  Capability                          Determines whether a business
                                      capability is available

  Authorization                       Determines whether an actor may
                                      perform an action

  Domain invariant                    Determines whether a business state
                                      transition is valid

  Feature flag                        Controls rollout/cohort exposure,
                                      not business entitlement

  Setting                             Supplies a governed value, such as
                                      a download limit
  -----------------------------------------------------------------------

A feature flag must never override a disabled capability, missing
authorization, or domain invariant.

## 2. Scope and domain boundaries

### 2.1 Shared domains --- exist in both modes

  -----------------------------------------------------------------------
  Domain                              Responsibility
  ----------------------------------- -----------------------------------
  Store Configuration                 Store identity, availability,
                                      policies, preferences

  Catalog & Products                  Products, categories, attributes,
                                      variants, digital files

  Pricing & Promotions                Pricing, discounts, coupons,
                                      campaigns, bundles

  Checkout & Orders                   Cart, checkout, order lifecycle,
                                      refunds, invoices

  License & Delivery                  License types/terms, entitlements,
                                      download limits/security

  Payments & Tax                      Payment rules, currency, tax,
                                      transaction limits

  Customers & Reviews                 Customer accounts, reviews,
                                      ratings, restrictions

  Storefront & Merchandising          Homepage, featured products,
                                      collections, search, sorting
  -----------------------------------------------------------------------

These domains must not fork by mode. Multi-vendor extensions integrate
through explicit contracts.

### 2.2 Multi-vendor capability domains

  -----------------------------------------------------------------------
  Domain                              Example capabilities
  ----------------------------------- -----------------------------------
  Seller Management                   `seller_management`,
                                      `seller_onboarding`,
                                      `seller_verification`

  Seller Catalog                      `seller_product_submission`,
                                      `seller_product_approval`

  Commission & Revenue                `commission_management`,
                                      `revenue_sharing`,
                                      `seller_fee_management`

  Seller Finance                      `seller_balance`, `seller_payout`,
                                      `seller_settlement`,
                                      `seller_reconciliation`

  Seller Governance                   `seller_performance`,
                                      `seller_disputes`,
                                      `seller_suspension`,
                                      `seller_compliance`

  Seller Experience                   `seller_dashboard`,
                                      `seller_notifications`,
                                      `seller_support`
  -----------------------------------------------------------------------

Some capabilities are shared, not inherently multi-vendor. For example,
`refund_management` is shared. Use precise names such as
`admin_product_approval`, `seller_product_submission`,
`seller_product_approval`, `store_affiliate_program`, and
`seller_affiliate_program`; avoid ambiguous keys.

### 2.3 Dependency direction

``` text
Marketplace Configuration
        |
        v
Operating Mode + Capability Resolver
        |
        +----------------------+---------------------+
        |                                            |
        v                                            v
Shared Marketplace Domains              Multi-vendor capability domains
(Product, Order, Payment, License,       (Seller, Commission, Seller Finance,
 Entitlement, Customer, Storefront)       Governance, Seller Experience)
        |                                            |
        +---------------- Explicit contracts -------+
                             |
                             v
                  Shared transaction lifecycle
```

Shared domains must not depend on seller dashboard or seller UI. Avoid
circular dependencies and controller-level settings access from domain
code.

## 3. Operating mode registry

Mode identifiers are immutable code-defined values. Database values must
be validated against this registry; arbitrary strings are forbidden.

  -----------------------------------------------------------------------
  Key                                 Meaning
  ----------------------------------- -----------------------------------
  `SINGLE_VENDOR`                     One store operator manages the
                                      catalog and store transactions

  `MULTI_VENDOR`                      Multiple approved sellers can
                                      own/submit products and participate
                                      in governed revenue/settlement
                                      flows
  -----------------------------------------------------------------------

Do not infer mode from seller row counts, null `seller_id`, menu
visibility, payout provider configuration, or feature flags. Existing
installations must run read-only discovery before an initial mode is
selected.

## 4. Capability registry

### 4.1 Registry contract

The registry lives in version-controlled code. Database records may
store approved overrides, but cannot define new capabilities.

Every entry defines:

-   Stable key, owner domain, description, risk level.
-   Allowed operating modes and default state per mode.
-   Required capabilities and prerequisite validators.
-   Required permissions and runtime enforcement points.
-   Disable strategy and whether approval/transition is required.
-   Historical/financial impact and registry schema version.

Illustrative PHP registry:

``` php
<?php

return [
    'seller_management' => [
        'domain' => 'Seller',
        'allowed_modes' => ['MULTI_VENDOR'],
        'default_by_mode' => [
            'SINGLE_VENDOR' => false,
            'MULTI_VENDOR' => true,
        ],
        'requires' => [],
        'risk' => 'high',
        'disable_strategy' => 'block_if_active_sellers',
        'permissions' => ['marketplace.capabilities.manage'],
    ],
    'seller_onboarding' => [
        'domain' => 'Seller',
        'allowed_modes' => ['MULTI_VENDOR'],
        'default_by_mode' => [
            'SINGLE_VENDOR' => false,
            'MULTI_VENDOR' => true,
        ],
        'requires' => ['seller_management'],
        'risk' => 'high',
        'disable_strategy' => 'block_if_pending_applications',
        'permissions' => ['seller.onboarding.manage'],
    ],
    'commission_management' => [
        'domain' => 'Commission',
        'allowed_modes' => ['MULTI_VENDOR'],
        'default_by_mode' => [
            'SINGLE_VENDOR' => false,
            'MULTI_VENDOR' => true,
        ],
        'requires' => ['seller_management'],
        'risk' => 'critical',
        'disable_strategy' => 'block_if_open_financial_obligations',
        'permissions' => ['commission.rules.manage'],
    ],
    'seller_payout' => [
        'domain' => 'SellerFinance',
        'allowed_modes' => ['MULTI_VENDOR'],
        'default_by_mode' => [
            'SINGLE_VENDOR' => false,
            'MULTI_VENDOR' => true,
        ],
        'requires' => ['seller_management', 'commission_management', 'seller_balance'],
        'risk' => 'critical',
        'disable_strategy' => 'block_if_unsettled_balance_or_payout',
        'permissions' => ['seller.payout.manage'],
    ],
    'refund_management' => [
        'domain' => 'Checkout',
        'allowed_modes' => ['SINGLE_VENDOR', 'MULTI_VENDOR'],
        'default_by_mode' => [
            'SINGLE_VENDOR' => true,
            'MULTI_VENDOR' => true,
        ],
        'requires' => [],
        'risk' => 'critical',
        'disable_strategy' => 'requires_maintenance_workflow',
        'permissions' => ['refund.manage'],
    ],
];
```

This is an example, not a complete registry. The implementation agent
must inventory actual modules/use cases before finalizing keys.

### 4.2 Resolution precedence

1.  Code registry defines capability identity, allowed modes,
    dependencies, and defaults.
2.  Active marketplace configuration supplies selected mode and approved
    overrides.
3.  Policy validation enforces prerequisites and dependency constraints.
4.  Authorization checks actor permissions for the requested action.
5.  Feature flags may restrict rollout only where explicitly designed.

An override cannot enable a capability forbidden by the registry or
current mode. Unknown keys fail closed.

### 4.3 Decision object

Return a structured decision, not a bare boolean:

``` php
final class CapabilityDecision
{
    public function __construct(
        public readonly string $key,
        public readonly bool $enabled,
        public readonly string $reason,
        public readonly string $operatingMode,
        public readonly int $configVersion,
        public readonly array $missingRequirements = [],
    ) {}
}
```

Stable reasons include `ENABLED_BY_MODE_DEFAULT`,
`ENABLED_BY_APPROVED_OVERRIDE`, `DISABLED_BY_OPERATING_MODE`,
`DISABLED_BY_CONFIGURATION`, `DISABLED_MISSING_PREREQUISITE`,
`DISABLED_BY_POLICY`, and `UNKNOWN_CAPABILITY`.

## 5. Dynamic settings navigation and access

Single-vendor navigation exposes the eight shared groups. Multi-vendor
retains those groups and conditionally adds Seller Management, Seller
Catalog, Commission & Revenue, Seller Finance, Seller Governance, and
Seller Experience.

Navigation is a projection of registered settings pages, effective
capabilities, actor permissions, and scope. Do not show empty groups.

Every endpoint and use case independently enforces:

1.  Authentication.
2.  Authorization/permission.
3.  Capability availability.
4.  Domain invariants.
5.  Input validation and marketplace/tenant scope.

Cover HTTP, direct URLs, APIs, workers, CLI commands, scheduled tasks,
and event handlers. Hiding a menu is never a security control.

## 6. Database design

### 6.1 Rules

-   Use normalized persistence for active mode, versions, overrides,
    transitions, and audit.
-   Keep the capability registry in code.
-   Store secret references only; never provider secrets in settings
    JSON.
-   Published configuration snapshots are immutable.
-   Use transactions, unique constraints, optimistic
    concurrency/locking, and UTC timestamps.
-   Do not add `seller_id` to every shared table speculatively.
-   Reuse existing audit/outbox infrastructure where it already
    satisfies the contract.
-   Adapt names, ID types, FK conventions, and migration style to the
    actual repository before writing migrations.

### 6.2 Proposed tables

#### `marketplace_settings`

One active configuration per marketplace/scope.

``` sql
CREATE TABLE marketplace_settings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    marketplace_key VARCHAR(80) NOT NULL,
    scope_type VARCHAR(24) NOT NULL DEFAULT 'GLOBAL',
    scope_id BIGINT UNSIGNED NULL,
    operating_mode VARCHAR(24) NOT NULL,
    active_config_version BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_marketplace_scope (marketplace_key, scope_type, scope_id),
    KEY idx_marketplace_mode_status (operating_mode, status)
);
```

If Fontmarket is currently global/single-store, do not introduce tenant
complexity without a demonstrated requirement. If nullable scope
uniqueness is not consistent across supported MySQL/MariaDB versions,
use a deterministic non-null scope key or another explicit uniqueness
strategy.

#### `marketplace_setting_versions`

``` sql
CREATE TABLE marketplace_setting_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    marketplace_setting_id BIGINT UNSIGNED NOT NULL,
    version_number BIGINT UNSIGNED NOT NULL,
    operating_mode VARCHAR(24) NOT NULL,
    config_payload JSON NOT NULL,
    registry_version VARCHAR(40) NOT NULL,
    status VARCHAR(20) NOT NULL,
    change_reason VARCHAR(500) NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_marketplace_version (marketplace_setting_id, version_number),
    KEY idx_setting_version_status (marketplace_setting_id, status, version_number)
);
```

`config_payload` is a validated, versioned snapshot---not arbitrary
key/value storage. If JSON behavior differs across supported engines,
use the repository's proven portable representation and validate JSON at
the application boundary.

#### `marketplace_capability_overrides`

``` sql
CREATE TABLE marketplace_capability_overrides (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    marketplace_setting_id BIGINT UNSIGNED NOT NULL,
    capability_key VARCHAR(100) NOT NULL,
    enabled TINYINT(1) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    config_version BIGINT UNSIGNED NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_marketplace_capability (marketplace_setting_id, capability_key),
    KEY idx_capability_enabled (capability_key, enabled)
);
```

#### `marketplace_mode_transitions`

``` sql
CREATE TABLE marketplace_mode_transitions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    marketplace_setting_id BIGINT UNSIGNED NOT NULL,
    from_mode VARCHAR(24) NOT NULL,
    to_mode VARCHAR(24) NOT NULL,
    status VARCHAR(24) NOT NULL,
    preflight_result JSON NULL,
    impact_summary JSON NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    executed_by BIGINT UNSIGNED NULL,
    idempotency_key VARCHAR(100) NOT NULL,
    failure_code VARCHAR(80) NULL,
    failure_detail TEXT NULL,
    requested_at DATETIME NOT NULL,
    approved_at DATETIME NULL,
    started_at DATETIME NULL,
    completed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_mode_transition_idempotency (idempotency_key),
    KEY idx_mode_transition_status (marketplace_setting_id, status, requested_at)
);
```

#### `marketplace_policy_versions` (conditional)

Use only if policy rules require an independent lifecycle from the
overall configuration version.

``` sql
CREATE TABLE marketplace_policy_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    policy_key VARCHAR(100) NOT NULL,
    version_number BIGINT UNSIGNED NOT NULL,
    policy_payload JSON NOT NULL,
    status VARCHAR(20) NOT NULL,
    effective_from DATETIME NULL,
    effective_until DATETIME NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_policy_version (policy_key, version_number),
    KEY idx_policy_effective (policy_key, status, effective_from, effective_until)
);
```

#### Audit log

Reuse the existing immutable audit log if possible. Otherwise create a
dedicated append-only log containing actor, action, scope, config
version, before/after hashes, reason, correlation ID, metadata, and
timestamp. Never cascade-delete audit history. Never store secret values
in audit metadata.

### 6.3 Referential and publication invariants

-   A version belongs to one settings scope.
-   A published version is immutable.
-   Overrides must reference registered keys at application validation
    time.
-   A transition references its settings scope and has a unique
    idempotency key.
-   Audit history survives settings lifecycle changes.
-   Publication atomically locks/checks the expected active version,
    validates the draft, persists the immutable version, updates the
    active pointer, and writes the audit/outbox event.
-   A stale `expected_config_version` returns a conflict and causes no
    partial write.

## 7. CodeIgniter 4 service contracts

Keep controllers thin. Domain code must not depend on HTTP
request/session objects.

### 7.1 Interfaces

``` php
<?php
namespace App\Marketplace\Application\Contracts;

use App\Marketplace\Domain\OperatingMode;
use App\Marketplace\Domain\CapabilityDecision;

interface OperatingModeProvider
{
    public function current(string $marketplaceKey): OperatingMode;
    public function currentVersion(string $marketplaceKey): int;
}

interface CapabilityResolver
{
    public function decide(string $marketplaceKey, string $capabilityKey): CapabilityDecision;
    public function decideMany(string $marketplaceKey, array $capabilityKeys): array;
}

interface CapabilityGuard
{
    public function assertEnabled(string $marketplaceKey, string $capabilityKey): void;
}

interface MarketplaceAuthorization
{
    public function assertCan(int $actorId, string $permission, string $marketplaceKey): void;
}

interface ModeTransitionPreflight
{
    public function inspect(string $marketplaceKey, string $targetMode): ModeTransitionReport;
}

interface MarketplaceConfigurationPublisher
{
    public function publish(
        string $marketplaceKey,
        int $expectedVersion,
        MarketplaceConfigurationDraft $draft,
        int $actorId
    ): PublishedConfiguration;
}
```

### 7.2 Mode type

``` php
<?php
namespace App\Marketplace\Domain;

enum OperatingMode: string
{
    case SINGLE_VENDOR = 'SINGLE_VENDOR';
    case MULTI_VENDOR = 'MULTI_VENDOR';
}
```

If the deployed PHP version does not support enums, use a validated
value object/constants. Do not accept arbitrary strings.

### 7.3 Use-case enforcement example

``` php
final class ApproveSellerApplication
{
    public function __construct(
        private CapabilityGuard $capabilities,
        private MarketplaceAuthorization $authorization,
        private SellerApplicationRepository $applications,
    ) {}

    public function execute(string $marketplaceKey, int $actorId, string $applicationId): void
    {
        $this->capabilities->assertEnabled($marketplaceKey, 'seller_onboarding');
        $this->authorization->assertCan(
            $actorId,
            'seller.application.approve',
            $marketplaceKey
        );

        $application = $this->applications->getForUpdate($applicationId);
        $application->approve($actorId);
        $this->applications->save($application);
    }
}
```

The seller aggregate still validates its own state transitions.
Capability checks do not replace domain invariants.

### 7.4 CI4 integration rules

-   Bind interfaces using the repository's existing
    service-provider/container conventions.
-   Do not instantiate independent resolvers in controllers, jobs, CLI,
    and event listeners.
-   HTTP filters may perform coarse checks, but application use cases
    must enforce capability and authorization again.
-   All entry points use the same resolver contract.
-   Adapt authentication helper names and controller conventions to the
    actual installed packages; examples are contracts, not assumptions
    about the repository.

### 7.5 Stable error codes

  -------------------------------------------------------------------------
  Code                                  Meaning
  ------------------------------------- -----------------------------------
  `CAPABILITY_UNKNOWN`                  Key is not registered

  `CAPABILITY_DISABLED`                 Capability unavailable in effective
                                        configuration

  `CAPABILITY_PREREQUISITE_MISSING`     Required setup/capability missing

  `MODE_TRANSITION_BLOCKED`             Preflight found blockers

  `CONFIG_VERSION_CONFLICT`             Expected version is stale

  `MARKETPLACE_PERMISSION_DENIED`       Actor lacks permission

  `MODE_TRANSITION_REQUIRES_APPROVAL`   Separate approval required
  -------------------------------------------------------------------------

Map to the API's existing error envelope/status conventions. Do not leak
sensitive preflight data to unauthorized actors.

## 8. Mode transition workflow

### 8.1 State machine

``` text
DRAFT -> PREFLIGHT -> AWAITING_APPROVAL -> APPROVED -> EXECUTING -> COMPLETED
                    \-> BLOCKED                         \-> FAILED
```

`CANCELLED` may be used before execution. Terminal states are immutable;
correction requires a new transition record.

### 8.2 Workflow

1.  Authorized actor requests target mode and supplies a reason.
2.  Application checks `marketplace.mode.request`.
3.  Preflight inspects target-mode prerequisites and current
    obligations.
4.  Persist transition record, idempotency key, and immutable preflight
    snapshot.
5.  Present impact summary, blockers, warnings, and approval
    requirements.
6.  A different authorized actor approves high-risk transitions
    (maker-checker).
7.  Executor re-runs critical checks to detect stale preflight results.
8.  Acquire transition lock and verify active config version.
9.  Publish new immutable configuration version and active mode
    atomically.
10. Emit transactional outbox event for cache invalidation and
    consumers.
11. Verify runtime postconditions and version convergence.
12. Mark completed only after required postconditions pass.

### 8.3 Single → Multi preflight

At minimum inspect:

-   Seller module migrations/schema and module health.
-   Seller identity, verification, terms, consent, and onboarding.
-   Seller product ownership/submission and approval/moderation.
-   Commission rules, effective dates, and historical snapshots.
-   Seller balance ledger and idempotent posting contracts.
-   Payout/settlement/reconciliation workflows.
-   Refund allocation, chargeback, and dispute behavior.
-   Roles, permissions, seller tokens, and tenant/store scope.
-   Notifications, support, reporting attribution, and audit.
-   Jobs, outbox consumers, webhook contracts, monitoring, and runbooks.
-   Payment/bank/cloud provider secret references and sandbox/mock
    verification.

Production credential checks are not required for credentialless audit.
Record them as `PRODUCTION_VERIFICATION_REQUIRED`; never mark them
passed based on mocks.

### 8.4 Multi → Single preflight

Block if any unresolved condition exists:

-   Active sellers without an approved deactivation/disposition policy.
-   Pending seller applications or product submissions.
-   Seller-owned active products without ownership disposition.
-   Unsettled seller balances or unreconciled ledger entries.
-   Pending/processing/retryable/disputed payouts.
-   Open commission accruals or revenue-share obligations.
-   Orders requiring seller allocation, refund allocation, or seller
    support.
-   Open seller disputes or compliance holds.
-   Scheduled jobs, tokens, or webhook subscriptions still executing
    seller workflows.

Never satisfy blockers by deleting rows, zeroing balances, force-closing
payouts, or silently reassigning ownership.

### 8.5 Idempotency, concurrency, and recovery

-   Every request has a unique idempotency key.
-   Lock or compare-and-swap the active config version.
-   Duplicate execution returns the existing transition result.
-   Workers verify transition state before side effects.
-   Expired leases are recoverable.
-   A completed transition is not reversed by merely restoring the
    previous mode string.
-   Recovery must account for side effects, seller activity, financial
    entries, and ownership changes. Prefer forward recovery/compensation
    to destructive rollback.

## 9. Security and policy rules

  -----------------------------------------------------------------------
  Layer                               Required responsibility
  ----------------------------------- -----------------------------------
  UI                                  Hide unavailable/unauthorized
                                      controls

  HTTP filter/route                   Authentication, coarse permission,
                                      request constraints

  Application use case                Capability + actor authorization

  Domain aggregate                    Valid state transition and business
                                      invariants

  Repository/database                 Constraints, transaction,
                                      uniqueness, locking

  Worker/CLI/event                    Same policy contract for machine
                                      execution
  -----------------------------------------------------------------------

Require stronger controls for mode changes, payout/commission
enablement, settlement policies, and disabling critical shared
capabilities: MFA/re-authentication where available, maker-checker,
reason capture, restricted roles, notification, and immutable audit.

Secrets must be stored outside ordinary settings payloads. Persist
references only. Mask values in UI/API; exclude them from logs,
exceptions, audit, and exports.

Fail closed for unknown capability, invalid mode, broken dependency
graph, or resolver failure on critical seller
finance/payout/mode-transition actions. A cache failure should not
unnecessarily block unrelated safe storefront reads.

## 10. Cache, events, and propagation

Use version-aware keys, for example:

``` text
marketplace:{scope}:config:v{configVersion}
marketplace:{scope}:capabilities:registry-{registryVersion}:v{configVersion}
```

Do not cache actor authorization decisions without actor/role/permission
dimensions and proven invalidation.

Versioned events through the existing transactional outbox:

-   `MarketplaceConfigurationPublished`
-   `MarketplaceOperatingModeTransitionRequested`
-   `MarketplaceOperatingModeTransitionApproved`
-   `MarketplaceOperatingModeChanged`
-   `MarketplaceCapabilityChanged`

Payloads contain IDs, keys, versions, and correlation IDs---not secrets
or full sensitive settings. Consumers are idempotent and reject
stale/out-of-order versions.

Measure active config version by app instance/worker, resolver
latency/errors, cache invalidation lag, outbox lag, transition
blockers/duration, unknown capability lookups, and denied use cases.
Alert on version drift, invalid mode, stuck transitions, unexpected
payout execution while disabled, and completion without postconditions.

## 11. Seller ownership and historical data

Do not make `seller_id` mandatory in all shared tables for
single-vendor. Introduce ownership only at the aggregate boundary where
it has real semantics.

Potential multi-vendor structures include:

-   Product ownership relation or explicit seller attribution on
    product.
-   Order-item seller allocation if a cart can contain multiple sellers.
-   Commission ledger entries linked to order items and seller accounts.
-   Seller balance ledger and payout aggregates.

Do not assume one customer order equals one seller. Preserve one
customer-facing order identity while modeling allocations explicitly.

Historical transactions retain seller/merchant attribution,
commission/tax calculation snapshots, and transaction-time policy
versions. Historical order rendering must not depend on current mode.
Licenses and entitlements follow their own lifecycle.

Before ownership migration: inventory schema and repository queries;
define ownership semantics; prepare deterministic dry-run/backfill;
verify counts/orphans/uniqueness/financial totals; deploy additive
schema before dependent code; document irreversible business side
effects. Never silently reassign existing records.

## 12. Settings UI contract

### Operating Mode page

Show current mode, active config version, mode implications, effective
capabilities/reasons, last actor/date, pending transition, and readiness
status for the alternate mode.

Actions: request change, run preflight, view impact, submit for
approval, approve/reject (authorized reviewer), view history.

### Capability page

Show capability name/domain, effective state, source, dependencies,
missing prerequisites, risk, required permission, and disable/approval
strategy. Do not allow arbitrary capability-key creation.

### Navigation

Generate navigation server-side from registered pages, effective
capabilities, and actor permissions. Endpoints still enforce access.
Avoid unauthorized menu flash during client loading and never send
secret values to the browser.

## 13. TDD implementation sequence

### MOM-00 --- Read-only discovery

Inventory existing settings, migrations, modules, route filters,
permission model, service registration, cache, event/outbox, audit,
seller code, jobs, and tests. Trace assumptions in repositories and use
cases. Produce a baseline and gap matrix before edits.

### MOM-01 --- Registry and domain types

Implement mode value object/enum, operating mode registry, capability
registry, dependency validation, and unit tests.

### MOM-02 --- Persistence and versioning

Add only missing tables/migrations, immutable versions, overrides,
transition persistence, idempotency, optimistic concurrency, and DB
integration tests.

### MOM-03 --- Resolver and enforcement

Implement resolver/guard and integrate HTTP, workers, CLI, scheduled
tasks, and event consumers. Test authorization separately from
capability.

### MOM-04 --- Dynamic navigation

Register settings pages with required capabilities and permissions. Test
navigation projection and direct route/API access in both modes.

### MOM-05 --- Single → Multi

Implement preflight, impact report, approval, idempotency, lock,
publication, outbox, and postconditions.

### MOM-06 --- Multi → Single

Implement seller/financial blockers, ownership disposition,
reconciliation, and safe recovery.

### MOM-07 --- Cache/events/operations

Test version propagation, drift metrics, duplicate/out-of-order events,
stale cache, and recovery.

### MOM-08 --- Full regression

Run both modes, MySQL 8.4, MariaDB, security tests, query/performance
checks, and evidence review. List production-only gaps separately.

## 14. TDD acceptance matrix

### Unit tests

  -----------------------------------------------------------------------
  ID                      Scenario                Expected
  ----------------------- ----------------------- -----------------------
  U-01                    Parse each registered   Valid
                          mode                    

  U-02                    Unknown mode            Rejected

  U-03                    Seller capability in    Disabled
                          single mode             

  U-04                    Unknown capability      Fail closed

  U-05                    Missing dependency      Disabled/publication
                                                  rejected

  U-06                    Override enables        Rejected
                          mode-forbidden          
                          capability              

  U-07                    Feature flag on,        Still disabled
                          capability off          

  U-08                    Capability on, actor    Denied
                          lacks permission        

  U-09                    Capability and          Continue to domain
                          permission pass         validation

  U-10                    Registry/config version Safe failure
                          mismatch                
  -----------------------------------------------------------------------

### Application/integration tests

  -----------------------------------------------------------------------
  ID                      Scenario                Expected
  ----------------------- ----------------------- -----------------------
  A-01                    Single-mode navigation  Shared groups only,
                                                  permission-filtered

  A-02                    Multi-mode navigation   Seller groups appear
                                                  only when
                                                  enabled/authorized

  A-03                    Hidden seller menu,     Denied
                          direct endpoint call    

  A-04                    Seller job executes in  Safe refusal/no-op per
                          single mode             job contract

  A-05                    Payout endpoint while   Denied; no ledger
                          disabled                mutation

  A-06                    Shared refund flow in   Works when
                          single mode             authorized/configured

  A-07                    Admin product approval  Works if
                          in single mode          registered/enabled

  A-08                    Unauthorized mode       Denied and audited
                          request                 

  A-09                    Same actor requests and Maker-checker rejects
                          approves                

  A-10                    Stale config version    Conflict; no partial
                          publish                 write

  A-11                    Duplicate idempotency   Existing result; no
                          key                     duplicate side effect

  A-12                    Duplicate config event  Idempotent

  A-13                    Stale instance config   Refresh or fail closed
                                                  for critical action

  A-14                    Audit event             No secret leakage

  A-15                    Prior config            New audit/version;
                          re-published            history unchanged
  -----------------------------------------------------------------------

### Transition tests

  -------------------------------------------------------------------------
  ID                      Scenario                Expected
  ----------------------- ----------------------- -------------------------
  T-01                    Single→Multi, missing   Blocked with explicit
                          prerequisites           report

  T-02                    Single→Multi, local     Approval and new version
                          prerequisites pass      required

  T-03                    Production provider     Mock/sandbox evidence
                          credential unavailable  only; production gap
                                                  stays open

  T-04                    Multi→Single with       Blocked absent approved
                          active seller           disposition

  T-05                    Multi→Single with       Blocked
                          unsettled balance       

  T-06                    Multi→Single with       Blocked
                          processing payout       

  T-07                    Multi→Single with open  Blocked
                          dispute                 

  T-08                    Multi→Single with all   May proceed after
                          obligations resolved    reconciliation/approval

  T-09                    Concurrent transitions  Only one wins

  T-10                    Executor crash          Lease recovery without
                                                  duplicate financial
                                                  effects

  T-11                    Postcondition failure   Not marked completed

  T-12                    Rollback after seller   Compensating plan
                          transactions            required; no mode-string
                                                  flip
  -------------------------------------------------------------------------

### Database and security tests

Run migrations/repository tests on MySQL 8.4 and the project's declared
MariaDB version. Verify unique scope behavior, JSON representation,
FKs/indexes, transaction isolation, row locks, UTC timestamps,
concurrent publication, and rollback behavior.

Test capability-key tampering, direct route access, worker/CLI bypass,
permission escalation, maker-checker self-approval, CSRF, replay,
idempotency collision, secret leakage, cache poisoning/staleness,
unauthorized preflight access, and mass assignment of `operating_mode`.

### Performance tests

Measure warm/cold resolver latency, batch capability resolution, query
count per settings page, invalidation propagation, concurrent reads
during publication, and lock contention. Do not execute one query per
capability/menu item. Resolve a page's capability set in a batch and
cache by config/registry version.

## 15. Acceptance criteria

-   [ ] One shared marketplace implementation serves both modes.
-   [ ] Mode and capability registries are code-defined, validated, and
    versioned.
-   [ ] Unknown capabilities fail closed.
-   [ ] Capability, authorization, feature flag, and domain invariant
    remain distinct.
-   [ ] Shared domains do not depend on seller UI/dashboard.
-   [ ] Published config snapshots are immutable and atomically
    activated.
-   [ ] Overrides cannot create unknown capabilities.
-   [ ] HTTP, worker, CLI, and event entry points enforce the central
    policy.
-   [ ] Hiding navigation does not bypass endpoint enforcement.
-   [ ] Seller payout/commission fail closed when unavailable.
-   [ ] Shared checkout/refund/license flows continue in single mode.
-   [ ] Historical records remain readable independent of current mode.
-   [ ] Both transition directions have preflight, approval,
    idempotency, audit, and postconditions.
-   [ ] Multi→Single blocks unresolved seller/financial obligations.
-   [ ] Cache/event propagation and config drift are observable.
-   [ ] MySQL 8.4 and MariaDB tests pass.
-   [ ] Production-only checks remain explicitly open until verified.

## 16. Required artifacts

1.  `MARKETPLACE-OPERATING-MODE-ARCHITECTURE.md`
2.  `MARKETPLACE-CAPABILITY-REGISTRY.md`
3.  `MARKETPLACE-SETTINGS-DOMAIN-MATRIX.csv`
4.  `MARKETPLACE-MODE-TRANSITION-MATRIX.md`
5.  `MARKETPLACE-OPERATING-MODE-TEST-MATRIX.md`
6.  `MARKETPLACE-OWNERSHIP-MIGRATION-PLAN.md` (only when seller
    ownership schema is introduced)
7.  `MARKETPLACE-PRODUCTION-GAPS.md`
8.  Migrations and tests following actual repository conventions

Every reported pass must include command/test name, environment, DB
engine/version, commit SHA, and evidence location.

## 17. Implementation agent instructions

### First pass is read-only

Before editing:

1.  Record branch, HEAD, and working-tree status.
2.  Inspect module/domain conventions and current settings
    implementation.
3.  Inspect migrations/schema, routes/filters, permissions, service
    registration, cache, events/outbox, audit.
4.  Search references to
    seller/vendor/commission/payout/settlement/ownership and mode
    assumptions.
5.  Trace settings navigation to endpoints and application use cases.
6.  Identify existing tests and CI commands.
7.  Produce a gap matrix: implemented and verified / implemented
    incomplete / missing / production verification required /
    architecture improvement recommended.

Do not create duplicate infrastructure when an equivalent existing
implementation already satisfies the contract.

### Preserve existing contracts

-   Do not reopen closed audit checkpoints without new contradictory
    evidence.
-   Do not change Product, Order, Payment, License, Entitlement, or
    Delivery contracts merely for seller convenience.
-   Do not add `seller_id` to all tables speculatively.
-   Do not alter financial semantics, historical snapshots, idempotency,
    or asset-delivery contracts without separately approved scope.
-   Do not delete or rewrite historical data.
-   Prefer additive migrations.

### Credentialless rule

-   Never ask for production payment, bank, cloud/S3, CDN, email, or
    webhook credentials.
-   Use mocks, local services, sandbox credentials, and test secrets.
-   Skip unsafe production-only validation.
-   Record each skipped validation with risk, trigger, owner, acceptance
    criteria, and required evidence.
-   Never mark a production gap passed/closed without production
    verification.

### TDD discipline

For each checkpoint: write a failing test, implement the smallest
compatible change, run focused tests, module integration tests, relevant
full suite, MySQL 8.4/MariaDB tests, inspect diff/migration safety, then
record evidence and residual gaps. Do not broad-refactor before tests
define the contract.

## 18. Checkpoints and exit gates

  -----------------------------------------------------------------------
  Checkpoint              Scope                   Exit gate
  ----------------------- ----------------------- -----------------------
  `MOM-00`                Read-only discovery     Existing schema,
                                                  routes, permissions,
                                                  services, tests mapped

  `MOM-01`                Registries              Validated
                                                  mode/capability
                                                  registry and unit tests

  `MOM-02`                Persistence             Migrations, immutable
                                                  versions, concurrency
                                                  tests

  `MOM-03`                Resolver/enforcement    HTTP/worker/CLI use
                                                  cases enforce
                                                  capability + permission

  `MOM-04`                Navigation              Dynamic navigation and
                                                  direct route access
                                                  tested

  `MOM-05`                Single→Multi            Preflight, approval,
                                                  idempotency,
                                                  postconditions tested

  `MOM-06`                Multi→Single            Seller/financial
                                                  blockers and
                                                  disposition tested

  `MOM-07`                Operations              Cache/events/version
                                                  drift/recovery tested

  `MOM-08`                Regression              Both modes pass;
                                                  production gaps listed
  -----------------------------------------------------------------------

A checkpoint is not closed because code exists. Closure requires passing
tests and evidence.

## 19. Final architecture rule

**Single Codebase + Shared Marketplace Domains + Operating Mode
Registry + Capability-Based Configuration + Centralized
Policy/Authorization + Controlled Mode Transitions.**

Operating mode changes which business capabilities, settings, and
navigation are available. It does not create a second marketplace, fork
core domains, erase historical data, bypass authorization, or weaken
financial/domain invariants.

Multi-vendor activation is accepted only when seller ownership,
commission, ledger, payout, settlement, dispute, support, security, and
operational prerequisites are proven---not merely because an
administrator can select `MULTI_VENDOR`.
