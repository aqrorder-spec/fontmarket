# ADR Index

| ADR | Decision | Status |
|---|---|---|
| [ADR-1](ADR-0001-technology-baseline.md) | PHP 8.4 + CodeIgniter 4.7.x (composer-locked) | PROPOSED |
| [ADR-2](ADR-0002-database-mysql-84.md) | MySQL 8.4 as primary database | PROPOSED |
| [ADR-3](ADR-0003-frontend-ci4-views-vite.md) | Server-rendered CI4 views + Vite, progressive enhancement | PROPOSED |
| [ADR-4](ADR-0004-queue-database-driver.md) | codeigniter4/queue with database driver for MVP | PROPOSED |
| [ADR-5](ADR-0005-authentication-shield.md) | CodeIgniter Shield for authentication, sessions, groups | PROPOSED |
| [ADR-6](ADR-0006-payment-gateway-interface-first.md) | PaymentGatewayInterface + fake/sandbox adapters; provider choice remains TBD | PROPOSED |
| [ADR-7](ADR-0007-object-storage-interface.md) | ObjectStorageInterface: local adapter default; S3 adapter with hand-rolled SigV4 | PROPOSED |
| [ADR-8](ADR-0008-ids-bigint-opaque-public-refs.md) | BIGINT auto-increment PKs; opaque public references | PROPOSED |
| [ADR-9](ADR-0009-search-database-fulltext.md) | MySQL FULLTEXT for MVP search behind SearchIndexingPort | PROPOSED |
| [ADR-10](ADR-0010-money-integer-minor-units.md) | Money as integer minor units + ISO-4217 currency code | PROPOSED |
| [ADR-11](ADR-0011-outbox-owned-by-notification.md) | outbox_events owned by Notification module; OutboxInterface for appends | PROPOSED |
| [ADR-12](ADR-0012-audit-owned-by-admin.md) | audit_logs owned by Admin module; AuditWriterInterface for writes | PROPOSED |
| [ADR-13](ADR-0013-views-centralized-app-views.md) | Views centralized in app/Views/{storefront,account,creator,admin} | PROPOSED |
| [ADR-14](ADR-0014-vendor-api-drift-install-gate.md) | Vendor API drift risk handled by owner install gate | PROPOSED |
| [ADR-15](ADR-0015-docs-language-english.md) | Repository docs, ADRs and commit messages in English | PROPOSED |
| [ADR-17](ADR-0017-composer-lock-committed.md) | Commit composer.lock for reproducible CI/deployments | ACCEPTED (2026-12-20, ERN-9) |
| [ADR-18](ADR-0018-cache-aside-file-handler-redis-swap.md) | Cache-aside over the framework cache; file handler MVP, Redis swap at deploy time | ACCEPTED (2026-12-20, Phase-6/PRD §15.2) |
| [ADR-19](ADR-0019-coupon-promotion-mkt.md) | Coupon/promotion MKT scope: coupon core only, platform-funded order-level discount, redemption at placement | ACCEPTED (2026-12-21, Phase-6/PRD §6.10) |
| [ADR-20](ADR-0020-route-filter-rate-limiting.md) | Route-filter rate limiting (token bucket, per-ip+path keys, tunable engineering defaults) on the PRD §14.1 abuse surfaces | ACCEPTED (2026-12-22, session-13 security harness) |
| [ADR-21](ADR-0021-paypal-gateway-adapter.md) | PayPal gateway adapter (OAuth2, idempotency, webhook, sandbox/live split) | ACCEPTED (2026-12-22, session 15 DEC-006) |
| [ADR-22](ADR-0022-s3-sigv4-adapter.md) | S3 adapter with hand-rolled SigV4 (presigned GET/PUT, INSTREAM policy) | ACCEPTED (2026-12-22, session 14 DEC-005) |
| [ADR-23](ADR-0023-clamd-antivirus-scanner.md) | ClamAV INSTREAM scanner, fail-closed policy for unscannable uploads | ACCEPTED (2026-12-22, session 14) |
| [ADR-24](ADR-0024-supported-currencies-idr-usd.md) | Supported currency set IDR + USD (DEC-009) | ACCEPTED (2026-12-22, session 15) |
| [ADR-25](ADR-0025-pre-order-payment-route-capability-preflight.md) | Pre-order payment-route capability preflight (provider x currency, fail-closed) | ACCEPTED (2026-12-22, session 17) |
| [ADR-26](ADR-0026-engagement-reviews-wishlist-activation.md) | Engagement activation: verified-purchase reviews (pre-moderation, 1..5 stars, unique buyer/product), reports, private-default wishlists, computed rating summary | ACCEPTED (2026-12-23, owner post-MVP instruction) |
| [ADR-27](ADR-0027-production-posture-fake-payment-fail-closed.md) | Production posture: fake payment fails closed (non-acknowledgable); sandbox routes env-gated; CI pipefail + gate manifest | ACCEPTED (2026-12-23, audit a9d1743c remediation wave 1) |
| [ADR-28](ADR-0028-finance-payment-idempotency-anchors.md) | Finance/payment idempotency schema anchors (account_key, source_key, payout unique, composite provider uniques), missing FKs, taxonomy rollback fix, OTF/WebP validation | ACCEPTED (2026-12-23, audit a9d1743c remediation wave 2) |
| [ADR-29](ADR-0029-atomic-transaction-foundation.md) | Atomic & transaction foundation: 3-state commit helper, stable payment idempotency key, cumulative refund bound + namespaced anchor, webhook serialization locks, conditional state transitions, atomic claims (outbox/tokens/grants/coupons/carts) | ACCEPTED (2026-12-23, audit a9d1743c remediation wave 3) |
| [ADR-30](ADR-0030-wave4-capture-settings-harness.md) | Wave 4: PayPal server-side capture seam + capture-on-return through the shared settlement; enforced runtime settings (delivery policy, maintenance gate, site name) with TBD-scoped wiring; sandboxed admin template preview; MinIO/ClamAV/Mailpit local drill harness | ACCEPTED (2026-12-24, audit a9d1743c remediation wave 4) |
| [ADR-31](ADR-0031-financial-p0-remediation.md) | Financial P0 wave: two-phase initiation + typed ambiguity recovery; order-eligibility settlement protocol with durable late-payment recovery cases; explicit platform coupon funding + promotion_expense subsidy legs; refund-cap serialization on the payment-transaction anchor with webhook/manual convergence; payout reservations on the creator/currency ledger-account anchor | ACCEPTED (2026-12-24, financial P0 audit prompt @ ad90b21) |
| [ADR-32](ADR-0032-p1rf01-cumulative-refund-allocation.md) | P1-RF-01 cumulative coupon refund allocation: order-level allocation anchor (finance_refund_allocations + per-creator applied state) with the identity locking read, cumulative target + delta booking, deterministic ascending-creator_id apportionment, fail-closed DEC-010 fee/tax/funding/over-cap/drift holds, refund_ref-first source_key | ACCEPTED (2026-12-24, financial P1 follow-up Batch A @ b1d2232) |
| [ADR-33](ADR-0033-refund-operation-identity.md) | P1-RF-02 refund operation identity + provider correlation: five-identifier model (refundRef as THE operation identity; providerRequestId = pure "refund-"+refundRef derivation, no column); PayPal contract carries custom_id + operation-key PayPal-Request-Id, webhook identity split (movement/capture/custom_id), refundResource lookup; the exact correlation ladder replaces amount selection, UNMATCHED arm is visible-and-held, the webhook lane never creates refund rows | ACCEPTED (2026-12-24, financial P1 follow-up Batch B @ fe43821) |
| [ADR-34](ADR-0034-refund-retry-and-recovery.md) | P1-RF-02 retry & recovery (ambiguous-outcome lifecycle): four separated surfaces (create / same-operation retry / reconcile / manual resolve) through ONE canonical finalizer; provider retention capability seam (PayPal documented 45-day replay window minus 5-day margin, null policy = never blind-replay); expired-window + unknown movement = durable refund_recovery_cases manual path, no POST; retry lease + fencing token (15-min TTL, idempotence beats fencing); atomic unmatched-webhook arm; legacy rows backfilled from created_at | ACCEPTED (2026-12-24, financial P1 follow-up retry/recovery @ 0868b1d) |
