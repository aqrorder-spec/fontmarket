# Permission Matrix (derived from PRD §3.3, explicit permission list)

Roles = Shield groups. Deny-by-default: permission not listed = denied. One user may hold several groups.

## Permissions

| Permission key | buyer | creator | moderator | finance | admin | Used by |
|---|---|---|---|---|---|---|
| catalog.public.read | ✓ (everyone incl. guest) | | | | | storefront |
| catalog.products.manage (own) | — | ✓ | | | ✓(any) | creator editor |
| catalog.products.view-own | — | ✓ | | | ✓ | creator list |
| moderation.products.decide | — | — | ✓ | | ✓ | moderation queue |
| moderation.products.suspend | — | — | ✓ | | ✓ | suspend/restore |
| catalog.taxonomy.manage | — | — | ✓ | | ✓ | categories/tags |
| catalog.collections.manage | — | — | ✓ | | ✓ | CAT-009 collection curation (public collections CRUD + product attach/detach) |
| creator.applications.decide | — | — | ✓ | | ✓ | approve/reject/suspend creator |
| creator.self.read | — | ✓ | | | ✓ | sales view |
| orders.self.read | ✓ | ✓(as buyer) | — | ✓(any) | ✓ | account orders |
| orders.any.read | — | — | — | ✓ | ✓ | admin monitor |
| checkout.execute | ✓ | ✓ | — | — | — | checkout |
| entitlements.self.read | ✓ | — | — | — | ✓ | library |
| downloads.request | ✓ | — | — | — | — | delivery |
| finance.ledger.read | — | — | — | ✓ | ✓ | finance views |
| finance.payouts.request | — | ✓ | — | — | — | payout request (own) |
| finance.payouts.approve | — | — | — | ✓ | ✓ | payout approval |
| finance.refunds.process | — | — | — | ✓ | ✓ | refund workflow |
| admin.users.manage | — | — | — | — | ✓ | user admin |
| admin.settings.manage | — | — | — | — | ✓ | settings |
| promotions.coupons.manage | — | — | — | — | ✓ | MKT coupon admin (create/update/activate/deactivate + redemption ledger; ADR-0019) |
| engagement.reviews.moderate | — | — | ✓ | — | ✓ | ENG review moderation (approve/reject/suspend/reinstate + report resolution; ADR-0026) |
| admin.audit.read | — | — | — | ✓ | ✓ | audit viewer |
| analytics.read | — | — | — | ✓ | ✓ | dashboards |
| assets.upload (own) | — | ✓ | — | — | ✓ | upload intents |
| notification.templates.manage | — | — | — | — | ✓ | email admin |
| localization.fx-rates.manage | — | — | — | — | ✓ | FX snapshot record CLI (D06-BUILD-01, DEC-022) |
| content.articles.manage | — | — | — | — | ✓ | CMS article write surface (D05-BUILD-01, CNT-001/CNT-002; author/editor/publisher separation is DEC-021 OPEN) |

Guest (visitor): public catalog read only. Buyers additionally: cart self-manage, account self-manage.

## Role assignment

- Registration → `buyer` group automatically.
- Creator application approved → add `creator` group (Identity command, audited).
- moderator/finance/admin assigned by admin (MFA recommended, AUTH-006).

## Enforcement rules

1. Permissions resolved once per request into `ActorContext` (RBAC-REQ-01).
2. Use-case boundary: `Authorizer->requirePermission($key)` before state mutation (RBAC-REQ-03).
3. Object-level ownership re-verified per resource (IDOR) regardless of permission (RBAC-REQ-04).
4. UI capability flags are cosmetic; server checks are authoritative.
5. Privilege changes audited via Admin `AuditWriterInterface`.
