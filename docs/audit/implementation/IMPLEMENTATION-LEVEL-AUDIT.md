# FontMarket — Implementation-Level Audit (Repository Evidence)

> **SUPERSEDED-BASELINE NOTICE (2026-12-28, Audit Wave A — read first):**
> this document's audited commit `24c1842` and its Actions run `#70`/`50824470965`
> are HISTORICAL evidence snapshots, not the current state. Its
> "Repository-wide findings" bullet claiming Engagement has "no route,
> application/domain implementation, migration, or module tests" is
> **SUPERSEDED 2026-12-23 by ADR-0026** (the owner scope activation; activation
> run `51122232125` @ `c6959ad`) — the Engagement module now carries 58 files /
> 3 migrations / 16 route registrations and is CI-VERIFIED. The body below is
> preserved verbatim as the historical audit record (append-only rule; nothing
> is silently rewritten). The CURRENT authoritative module evidence is
> `docs/audit/implementation/MODULE-EVIDENCE.csv` (Engagement row corrected in
> Wave A) and the 28-module master inventory
> `docs/audit/MODULE-28-MASTER-INVENTORY.md` (current HEAD, first-hand counts,
> the ten NO-MODULE-ROOT domains, the MOM audit and the owner/production
> registers). Current code-carrying CI evidence: run `52283553054` @ `9a7f2b8`
> (Tests 2135/9707 + 37 env-gated skips, Security 260/834, MysqlConcurrency
> 37/2293, migrations:gate 3× PASSED, composer audit 0).

**Repository:** `aqrorder-spec/fontmarket`  
**Branch:** `main`  
**Audited commit:** `24c1842d6e67fba9823aaf8fce1759e07bd54a97`  
**Latest observed Actions run:** #70 — success — https://github.com/aqrorder-spec/fontmarket/actions/runs/50824470965  
**PRD:** `docs/PRD-v2.2.md` (Draft, 2026-12-18)  
**Traceability source:** `docs/TRACEABILITY.md` (generated 2026-12-20)  

## Status semantics

- **VERIFIED-CI** — matching implementation and tests are present in repository traceability/tree and the latest observed CI run is green. This does not mean every external dependency or production operation is verified.
- **BLOCKED** — implementation/tests exist, but an external integration, policy decision, owner sign-off, or critical production configuration prevents production-ready closure.
- **MISSING** — expected module/route/code/test evidence is absent from the inspected main-branch tree.
- **TBD** — behavior is explicitly awaiting a Product Owner decision. No behavior should be invented.

## Repository-wide findings

- The repository has 18 module directories in its module inventory, but `Engagement` has no route, application/domain implementation, migration, or module tests in the inspected tree. SDD Ledger also describes Promotion/Engagement as inert stubs at the original checkpoint; Promotion has since acquired a real coupon slice, while Engagement remains absent.
- `docs/TRACEABILITY.md` provides requirement-to-code/test `@covers` mapping for many requirements, but is not a substitute for inspecting every runtime branch, pagination query, migration on clean MySQL, or external integration.
- CI runs #68, #69, and #70 were observed successful; #70 is for the audited commit. The repository's SDD Ledger still records WAV-01 and checkpoint states as `NEEDS_REVIEW`; reconcile that stale waiver/status text with current CI evidence, and retain owner staging sign-off as a separate gate.
- Test suite evidence includes mocks/fakes/in-memory repositories. This is appropriate for deterministic business logic but does not prove live payment, S3, malware scanning, SMTP, payout rails, production MySQL query plans, backups, or load capacity.
- Storefront and list pagination are partly visible from route/query contracts (Search: page >= 1, default 24, max 100; Order list has EXPLAIN-plan test). A full page-by-page view/cache/activity instrumentation audit remains a separate detailed pass; do not mark every storefront route as fully verified solely because a controller exists.

## Module evidence summary

| Module | Status | Route/controller | Application | Domain | Migration | Tests |
|---|---|---|---|---|---|---|
| Admin | **VERIFIED-CI** | DashboardController, AuditController, UsersController | AuditLogQuery, UsersMonitorQuery | AuditLogEntry; read contracts | CreateAuditLogs migration | AdminAccessTest; AuditLogRepositoryTest; UsersMonitorReadTest; AuditLogQueryTest; DashboardControllerTest; DatabaseAuditWriterTest |
| Analytics | **VERIFIED-CI** | DashboardController, FunnelReportController, PruneAnalyticsCommand | PruneAnalytics; AnalyticsDashboardQuery; AnalyticsFunnelQuery | AnalyticsEvent + aggregate/funnel read contracts | CreateAnalyticsTables migration | AnalyticsAccessTest; FunnelReportPageTest; AnalyticsFunnelReportTest; AnalyticsReadsExplainPlanTest; AnalyticsRepositoryTest; AnalyticsDashboardLimitTest; AnalyticsRecorderTest; MinimumEventCoverageTest; NameMapTest; PruneAnalyticsTest; RecorderActorExtractionTest |
| Asset | **BLOCKED** | CreatorAssetsController; AssetProcessQueueCommand | AttachProductAsset; CompleteUploadSession; InitiateUploadSession; ProcessUploadSession; RequestAssetDownload; AssetQuery | Asset, AssetVersion, UploadSession, ScanResult; scanner/validator/storage contracts | CreateAssetTables migration | AssetNeverReadyBeforeScanTest; QuarantineRejectPathTest; UploadPermissionGateTest; AssetQueryBatchReadsTest; AssetTablesMigrationTest; LocalFilesystemAdapterTest; UploadLifecycleWithFakesTest; validator/key/status tests |
| Cart | **VERIFIED-CI** | CartController | AddItemToCart; UpdateItemQuantity; RemoveItemFromCart; ClearCart; CleanupExpiredCarts; CartReadQuery | Cart, CartItem; cart/product projection contracts | CreateCartTables migration | CartAccessTest; DatabaseCartRepositoryTest; AddItemToCartTest; CartReadQueryTest; CleanupExpiredCartsTest; UpdateItemQuantityTest |
| Catalog | **VERIFIED-CI** | PublicCatalogController; CreatorProductsController; CreatorFontStylesController; CreatorFontMetadataController; CreatorProductPricingController; AdminModerationController; AdminTaxonomyController; AdminProductVersionsController; AdminCollectionsController; PublicCollectionsController; SpecimenController | 31 command/query files incl CreateProduct, UpdateProduct, SubmitProductForReview, DecideProduct, PublishProduct, ArchiveProduct, style/taxonomy/metadata/pricing/version/collection commands and read queries | Product, FontFamily, FontStyle, FontMetadata, Taxonomy, LicenseOption, ProductVersion, Collection; repository contracts | CreateCatalogTables; CreateProductLicenseOptions; CreateCollections; AddTaxonomyMapIndexes | 25 Catalog feature/integration/unit tests incl IDOR, moderation, public visibility, specimen, version history, collections, repository/migration/EXPLAIN |
| Checkout | **VERIFIED-CI** | CheckoutController | InitiateCheckout; ConfirmCheckout; ApplyCouponToCheckout; RemoveCouponFromCheckout; AbandonCheckout; CheckoutSessionQuery | CheckoutSession; cart/product/license/asset projection contracts | CreateCheckoutSessions; AddCheckoutOrderFk; AddCouponCodeToCheckoutSessions | CheckoutAccessTest; CheckoutCouponFlowTest; DatabaseCheckoutSessionRepositoryTest; CheckoutCouponCommandsTest; CheckoutSessionStatusTest; ConfirmCheckoutCouponTest; ConfirmCheckoutTest; InitiateCheckoutTest |
| Creator | **VERIFIED-CI** | PublicStoreController; ApplyController; StoreController; PayoutProfileController; AdminDecisionsController | CreatorEligibilityQuery; CreatorPublicProfileQuery; commands for application/store lifecycle | CreatorApplication, CreatorStore, CreatorPayoutProfile; repositories and status enum | CreateCreatorTables migration | CreatorApplicationDecisionAuthzTest; CreatorStoreIdorTest; PublicStoreVisibilityTest; CreatorTablesMigrationTest; ApplicationStatusTransitionsTest; PayoutProfileEncryptionTest; StoreSlugRuleTest |
| Delivery | **VERIFIED-CI** | DownloadsController | RequestDownload; RedeemGrant; DownloadGrantQuery; EntitlementAuthorizationQuery; DeliveryStatsQuery | DownloadGrant, DownloadEvent; grant/status contracts | CreateDeliveryTables migration | DownloadAccessTest; DatabaseDeliveryRepositoryTest; EntitlementAuthorizationQueryTest; GrantStatusTest; RedeemGrantTest; RequestDownloadTest |
| Engagement | **MISSING** | MISSING | MISSING | MISSING | MISSING | No Engagement-specific tests found |
| Finance | **BLOCKED** | Creator SalesController; Admin FinanceController | ApprovePayout; GenerateCreatorStatement; ProcessPayout; ReconcilePayouts; RecordOrderSettlement; RecordRefundAdjustment; RequestPayout; CreatorStatementQuery; FinanceOverviewQuery; PayableQuery | Ledger, commission rules, payout entities/repositories | CreateFinanceTables migration | FinanceAccessTest; FinanceRepositoryTest; PayableComputationTest; PayoutMachineTest; RecordOrderSettlementTest; RecordRefundAdjustmentTest; RequestPayoutTest |
| Identity | **VERIFIED-CI** | RegisterController; LoginController; LogoutController; ForgotPasswordController; ResetPasswordController; VerifyEmailController; ProfileController; ResendVerificationController | RegisterUser; UpdateProfile; RequestEmailVerification; RequestPasswordReset; ResetPassword; VerifyEmail; GrantCreatorGroup; UserQuery | IdentityToken, UserProfile; token/profile contracts; MFA policy | CreateUserProfiles; CreateIdentityTokens; AddEmailVerifiedAtToUserProfiles | RegisterLoginFlowTest; EmailVerificationFlowTest; ResetPasswordFlowTest; UserProfileMigrationTest; IdentityTokenPolicyTest; MfaPolicyTest; UserRegisteredEventTest |
| License | **BLOCKED** | AdminTemplatesController; LibraryController; IssueEntitlementsCommand | ChangeEntitlementStatus; IssueEntitlementsForOrder; EntitlementQuery; LicenseOptionQuery; LicenseReceiptQuery | Entitlement, LicenseSnapshot, LicenseTemplate; repositories/status | CreateLicenseTemplates; CreateLicenseSnapshotsEntitlements | LibraryAccessTest; LicenseTemplatesAdminAuthzTest; EntitlementRepositoryTest; LicenseTemplatesMigrationTest; EntitlementStatusTest; IssueEntitlementsForOrderTest; LicenseTemplateRulesTest; ReceiptHashTest |
| Notification | **VERIFIED-CI** | TemplatesController; OutboxProcessCommand | DispatchEmailNotification; TemplateCrud; TemplateAdminQuery | NotificationTemplate, NotificationAttempt, OutboxEvent; outbox contracts | CreateNotificationTables migration | TemplateAdminAccessTest; OutboxRepositoryTest; DatabaseOutboxTest; DispatchEmailTest; OutboxProcessorTest; TemplateMappingTest |
| Order | **VERIFIED-CI** | OrdersController; ExpireOrdersCommand | PlaceOrder; MutateOrderStatus; OrderQuery; OrderSnapshotQuery | Order, OrderItem, OrderStatusHistory; state enum/events | CreateOrderTables; AddCouponSnapshotToOrders | OrderAccessTest; DatabaseOrderRepositoryTest; OrderListExplainPlanTest; OrderNumberTest; OrderStatusTest; PlaceOrderTest |
| Payment | **BLOCKED** | WebhookController; SandboxController; ReconcilePaymentsCommand | InitiatePayment; ProcessRefund; ProcessWebhook; ReconcilePayments; PaymentAdminQuery; PaymentStatusQuery | PaymentAttempt, PaymentTransaction, PaymentWebhookEvent, Refund; gateway contract | CreatePaymentTables migration | WebhookRouteTest; PaymentTablesMigrationTest; FakeGatewayHmacTest; InitiatePaymentTest; PaymentMachineTest; PaymentStatusQueryTest; ProcessRefundTest; ProcessWebhookTest |
| Promotion | **VERIFIED-CI** | AdminCouponsController; CheckoutController coupon endpoints | CreateCoupon; UpdateCoupon; EvaluateCoupon; RecordCouponRedemption; SetCouponActive; CouponQuery | Coupon, CouponRedemption; repository contracts | CreatePromotionTables migration | CouponsAdminTest; CouponRepositoryTest; CouponEvaluationTest; checkout coupon feature/unit tests |
| Search | **VERIFIED-CI** | SearchController | SearchProductsQuery | SearchCriteria, SearchFilters, SearchTerm; SearchAdapter contract; PublishedProductProjection | No Search-owned migration (uses Catalog published projection) | SearchResultsPageTest; SearchQueryOverFakeAdapterTest; FilterCompositionTest; SearchCriteriaTest; SearchFiltersTest; SearchPerformedEventTest; SearchTermSanitizationTest; TermMatchingCompositionTest |
| Settings | **BLOCKED** | SettingsController | SettingsAdminQuery; SettingsService (service layer) | SettingDefinition and validation exceptions | No Settings-owned migration found | SettingsAccessTest; SettingsCatalogTest; SettingsServiceTest |

## Per-module findings and closure notes

### Admin — VERIFIED-CI

- **Routes:** GET /admin, /admin/audit, /admin/users
- **Controller/command entry points:** DashboardController, AuditController, UsersController
- **Application:** AuditLogQuery, UsersMonitorQuery
- **Domain:** AuditLogEntry; read contracts
- **Migration:** CreateAuditLogs migration
- **Tests:** AdminAccessTest; AuditLogRepositoryTest; UsersMonitorReadTest; AuditLogQueryTest; DashboardControllerTest; DatabaseAuditWriterTest
- **Audit note:** Admin is intentionally monitor/read-focused; no generic CRUD for audit records. Check privileged admin write surfaces elsewhere.

### Analytics — VERIFIED-CI

- **Routes:** GET /admin/analytics, /admin/analytics/funnel; CLI prune
- **Controller/command entry points:** DashboardController, FunnelReportController, PruneAnalyticsCommand
- **Application:** PruneAnalytics; AnalyticsDashboardQuery; AnalyticsFunnelQuery
- **Domain:** AnalyticsEvent + aggregate/funnel read contracts
- **Migration:** CreateAnalyticsTables migration
- **Tests:** AnalyticsAccessTest; FunnelReportPageTest; AnalyticsFunnelReportTest; AnalyticsReadsExplainPlanTest; AnalyticsRepositoryTest; AnalyticsDashboardLimitTest; AnalyticsRecorderTest; MinimumEventCoverageTest; NameMapTest; PruneAnalyticsTest; RecorderActorExtractionTest
- **Audit note:** Evidence supports dashboard/funnel/event recorder/prune. Event retention, consent and full storefront instrumentation require separate end-to-end proof.

### Asset — BLOCKED

- **Routes:** GET /creator/assets; GET upload; POST upload-intents; POST sessions/{id}/complete
- **Controller/command entry points:** CreatorAssetsController; AssetProcessQueueCommand
- **Application:** AttachProductAsset; CompleteUploadSession; InitiateUploadSession; ProcessUploadSession; RequestAssetDownload; AssetQuery
- **Domain:** Asset, AssetVersion, UploadSession, ScanResult; scanner/validator/storage contracts
- **Migration:** CreateAssetTables migration
- **Tests:** AssetNeverReadyBeforeScanTest; QuarantineRejectPathTest; UploadPermissionGateTest; AssetQueryBatchReadsTest; AssetTablesMigrationTest; LocalFilesystemAdapterTest; UploadLifecycleWithFakesTest; validator/key/status tests
- **Audit note:** Tests cover lifecycle with fakes/local adapter; production no-op scanner and local storage default are blockers. Real malware scanner and private S3 staging proof absent.

### Cart — VERIFIED-CI

- **Routes:** GET /cart; POST items, quantity, remove, clear
- **Controller/command entry points:** CartController
- **Application:** AddItemToCart; UpdateItemQuantity; RemoveItemFromCart; ClearCart; CleanupExpiredCarts; CartReadQuery
- **Domain:** Cart, CartItem; cart/product projection contracts
- **Migration:** CreateCartTables migration
- **Tests:** CartAccessTest; DatabaseCartRepositoryTest; AddItemToCartTest; CartReadQueryTest; CleanupExpiredCartsTest; UpdateItemQuantityTest
- **Audit note:** CRUD-like cart operations have feature/integration/unit evidence. Repricing and concurrency need production-like DB verification.

### Catalog — VERIFIED-CI

- **Routes:** Public catalog/categories/collections/specimen; creator product/style/metadata/pricing; admin taxonomy/moderation/version/collections
- **Controller/command entry points:** PublicCatalogController; CreatorProductsController; CreatorFontStylesController; CreatorFontMetadataController; CreatorProductPricingController; AdminModerationController; AdminTaxonomyController; AdminProductVersionsController; AdminCollectionsController; PublicCollectionsController; SpecimenController
- **Application:** 31 command/query files incl CreateProduct, UpdateProduct, SubmitProductForReview, DecideProduct, PublishProduct, ArchiveProduct, style/taxonomy/metadata/pricing/version/collection commands and read queries
- **Domain:** Product, FontFamily, FontStyle, FontMetadata, Taxonomy, LicenseOption, ProductVersion, Collection; repository contracts
- **Migration:** CreateCatalogTables; CreateProductLicenseOptions; CreateCollections; AddTaxonomyMapIndexes
- **Tests:** 25 Catalog feature/integration/unit tests incl IDOR, moderation, public visibility, specimen, version history, collections, repository/migration/EXPLAIN
- **Audit note:** Strongest traceability coverage. Need audit every storefront pagination query and cache invalidation against actual implementation, not infer from routes.

### Checkout — VERIFIED-CI

- **Routes:** POST checkout sessions/confirm/coupon/remove/abandon; GET session/return
- **Controller/command entry points:** CheckoutController
- **Application:** InitiateCheckout; ConfirmCheckout; ApplyCouponToCheckout; RemoveCouponFromCheckout; AbandonCheckout; CheckoutSessionQuery
- **Domain:** CheckoutSession; cart/product/license/asset projection contracts
- **Migration:** CreateCheckoutSessions; AddCheckoutOrderFk; AddCouponCodeToCheckoutSessions
- **Tests:** CheckoutAccessTest; CheckoutCouponFlowTest; DatabaseCheckoutSessionRepositoryTest; CheckoutCouponCommandsTest; CheckoutSessionStatusTest; ConfirmCheckoutCouponTest; ConfirmCheckoutTest; InitiateCheckoutTest
- **Audit note:** Authenticated-only checkout is implemented; guest checkout explicitly TBD (DEC-009). Gateway handoff integration remains separate.

### Creator — VERIFIED-CI

- **Routes:** Public /creators/{slug}; creator apply/store/payout profile; admin application decision
- **Controller/command entry points:** PublicStoreController; ApplyController; StoreController; PayoutProfileController; AdminDecisionsController
- **Application:** CreatorEligibilityQuery; CreatorPublicProfileQuery; commands for application/store lifecycle
- **Domain:** CreatorApplication, CreatorStore, CreatorPayoutProfile; repositories and status enum
- **Migration:** CreateCreatorTables migration
- **Tests:** CreatorApplicationDecisionAuthzTest; CreatorStoreIdorTest; PublicStoreVisibilityTest; CreatorTablesMigrationTest; ApplicationStatusTransitionsTest; PayoutProfileEncryptionTest; StoreSlugRuleTest
- **Audit note:** Payout profile CRUD exists as creator-facing data, but payout execution belongs Finance and KYC/provider decision remains TBD.

### Delivery — VERIFIED-CI

- **Routes:** POST account/downloads/{entitlement}; GET latest stream
- **Controller/command entry points:** DownloadsController
- **Application:** RequestDownload; RedeemGrant; DownloadGrantQuery; EntitlementAuthorizationQuery; DeliveryStatsQuery
- **Domain:** DownloadGrant, DownloadEvent; grant/status contracts
- **Migration:** CreateDeliveryTables migration
- **Tests:** DownloadAccessTest; DatabaseDeliveryRepositoryTest; EntitlementAuthorizationQueryTest; GrantStatusTest; RedeemGrantTest; RequestDownloadTest
- **Audit note:** Authorization and grant tests exist; real private object storage, signed URL and stream integration require staging proof.

### Engagement — MISSING

- **Routes:** No module route file found; no module source/migrations/tests found in tree
- **Controller/command entry points:** MISSING
- **Application:** MISSING
- **Domain:** MISSING
- **Migration:** MISSING
- **Tests:** No Engagement-specific tests found
- **Audit note:** PRD §6.11 / post-MVP capabilities cannot be treated as implemented. Wishlist/reviews/follow/collections must be scoped and implemented or explicitly deferred.

### Finance — BLOCKED

- **Routes:** GET creator/sales; POST payouts; GET admin overview/payouts/reconciliation; POST approve/process
- **Controller/command entry points:** Creator SalesController; Admin FinanceController
- **Application:** ApprovePayout; GenerateCreatorStatement; ProcessPayout; ReconcilePayouts; RecordOrderSettlement; RecordRefundAdjustment; RequestPayout; CreatorStatementQuery; FinanceOverviewQuery; PayableQuery
- **Domain:** Ledger, commission rules, payout entities/repositories
- **Migration:** CreateFinanceTables migration
- **Tests:** FinanceAccessTest; FinanceRepositoryTest; PayableComputationTest; PayoutMachineTest; RecordOrderSettlementTest; RecordRefundAdjustmentTest; RequestPayoutTest
- **Audit note:** Code/tests exist, but commission/currency/payout schedule/minimum/hold/refund/tax decisions are unresolved in SDD ledger. External transfer/reconciliation requires owner/provider evidence.

### Identity — VERIFIED-CI

- **Routes:** Register/login/logout/forgot/reset/verify/resend/profile routes
- **Controller/command entry points:** RegisterController; LoginController; LogoutController; ForgotPasswordController; ResetPasswordController; VerifyEmailController; ProfileController; ResendVerificationController
- **Application:** RegisterUser; UpdateProfile; RequestEmailVerification; RequestPasswordReset; ResetPassword; VerifyEmail; GrantCreatorGroup; UserQuery
- **Domain:** IdentityToken, UserProfile; token/profile contracts; MFA policy
- **Migration:** CreateUserProfiles; CreateIdentityTokens; AddEmailVerifiedAtToUserProfiles
- **Tests:** RegisterLoginFlowTest; EmailVerificationFlowTest; ResetPasswordFlowTest; UserProfileMigrationTest; IdentityTokenPolicyTest; MfaPolicyTest; UserRegisteredEventTest
- **Audit note:** MFA has policy unit test, not proof of end-to-end MFA enrollment/challenge. Shield session behavior and prod email delivery require staging verification.

### License — BLOCKED

- **Routes:** GET admin license templates CRUD-ish; account/library list/detail/receipt
- **Controller/command entry points:** AdminTemplatesController; LibraryController; IssueEntitlementsCommand
- **Application:** ChangeEntitlementStatus; IssueEntitlementsForOrder; EntitlementQuery; LicenseOptionQuery; LicenseReceiptQuery
- **Domain:** Entitlement, LicenseSnapshot, LicenseTemplate; repositories/status
- **Migration:** CreateLicenseTemplates; CreateLicenseSnapshotsEntitlements
- **Tests:** LibraryAccessTest; LicenseTemplatesAdminAuthzTest; EntitlementRepositoryTest; LicenseTemplatesMigrationTest; EntitlementStatusTest; IssueEntitlementsForOrderTest; LicenseTemplateRulesTest; ReceiptHashTest
- **Audit note:** Entitlement/template flows have tests. License taxonomy and refund/revocation behavior remain DEC-012/013; policy approval required.

### Notification — VERIFIED-CI

- **Routes:** GET/POST admin notification templates; worker outbox dispatch
- **Controller/command entry points:** TemplatesController; OutboxProcessCommand
- **Application:** DispatchEmailNotification; TemplateCrud; TemplateAdminQuery
- **Domain:** NotificationTemplate, NotificationAttempt, OutboxEvent; outbox contracts
- **Migration:** CreateNotificationTables migration
- **Tests:** TemplateAdminAccessTest; OutboxRepositoryTest; DatabaseOutboxTest; DispatchEmailTest; OutboxProcessorTest; TemplateMappingTest
- **Audit note:** Queue/outbox tested with fake email; real SMTP deliverability, bounce/complaint and production queue operational proof absent.

### Order — VERIFIED-CI

- **Routes:** GET account/orders and detail
- **Controller/command entry points:** OrdersController; ExpireOrdersCommand
- **Application:** PlaceOrder; MutateOrderStatus; OrderQuery; OrderSnapshotQuery
- **Domain:** Order, OrderItem, OrderStatusHistory; state enum/events
- **Migration:** CreateOrderTables; AddCouponSnapshotToOrders
- **Tests:** OrderAccessTest; DatabaseOrderRepositoryTest; OrderListExplainPlanTest; OrderNumberTest; OrderStatusTest; PlaceOrderTest
- **Audit note:** Buyer-scoped read/pagination and order transitions have tests. Refund policy remains business TBD.

### Payment — BLOCKED

- **Routes:** POST webhooks/payments/{provider}; fake sandbox GET/POST; reconcile command
- **Controller/command entry points:** WebhookController; SandboxController; ReconcilePaymentsCommand
- **Application:** InitiatePayment; ProcessRefund; ProcessWebhook; ReconcilePayments; PaymentAdminQuery; PaymentStatusQuery
- **Domain:** PaymentAttempt, PaymentTransaction, PaymentWebhookEvent, Refund; gateway contract
- **Migration:** CreatePaymentTables migration
- **Tests:** WebhookRouteTest; PaymentTablesMigrationTest; FakeGatewayHmacTest; InitiatePaymentTest; PaymentMachineTest; PaymentStatusQueryTest; ProcessRefundTest; ProcessWebhookTest
- **Audit note:** Webhook path and fake-gateway tests pass, but provider selection DEC-006 is TBD; real provider sandbox, settlement/refund and webhook signature proof are absent.

### Promotion — VERIFIED-CI

- **Routes:** GET/POST admin coupons; update/activate/deactivate/redemptions; checkout coupon seam
- **Controller/command entry points:** AdminCouponsController; CheckoutController coupon endpoints
- **Application:** CreateCoupon; UpdateCoupon; EvaluateCoupon; RecordCouponRedemption; SetCouponActive; CouponQuery
- **Domain:** Coupon, CouponRedemption; repository contracts
- **Migration:** CreatePromotionTables migration
- **Tests:** CouponsAdminTest; CouponRepositoryTest; CouponEvaluationTest; checkout coupon feature/unit tests
- **Audit note:** Coupon CRUD and checkout application exist. Campaign/referral/affiliate should not be inferred; validate concurrency/rollback on production-like DB.

### Search — VERIFIED-CI

- **Routes:** GET /search and /search/suggest
- **Controller/command entry points:** SearchController
- **Application:** SearchProductsQuery
- **Domain:** SearchCriteria, SearchFilters, SearchTerm; SearchAdapter contract; PublishedProductProjection
- **Migration:** No Search-owned migration (uses Catalog published projection)
- **Tests:** SearchResultsPageTest; SearchQueryOverFakeAdapterTest; FilterCompositionTest; SearchCriteriaTest; SearchFiltersTest; SearchPerformedEventTest; SearchTermSanitizationTest; TermMatchingCompositionTest
- **Audit note:** Search tested over fake adapter; actual full-text engine/index strategy and production relevance/performance require staging/load evidence.

### Settings — BLOCKED

- **Routes:** GET/POST /admin/settings
- **Controller/command entry points:** SettingsController
- **Application:** SettingsAdminQuery; SettingsService (service layer)
- **Domain:** SettingDefinition and validation exceptions
- **Migration:** No Settings-owned migration found
- **Tests:** SettingsAccessTest; SettingsCatalogTest; SettingsServiceTest
- **Audit note:** Current settings appear catalog/service-driven; verify persistence/versioning and all setting keys. Secrets must remain env/secret-manager controlled.

## Cross-cutting CRUD, read, pagination, and storefront evidence

### What is confirmed
- Catalog route declares public product/category/collection reads, creator product/style/metadata/pricing management, moderation, version history and specimen interaction. Traceability lists corresponding Catalog requirements and feature/integration/unit tests.
- Search route explicitly documents `page >= 1`, default `perPage=24`, maximum 100, allowlisted sort (`relevance`, `price_asc`, `price_desc`, `newest`) and filters. Search feature/integration/unit tests exist, but the integration test is named `SearchQueryOverFakeAdapterTest`.
- Order account route explicitly documents newest-first paginated buyer-scoped list and detail; `OrderListExplainPlanTest` exists.
- Cart routes provide read/add/update quantity/remove/clear. Feature access test and repository/unit tests exist.
- Admin audit and users-monitor routes are read-only GETs. This is appropriate for immutable audit records; it is not generic admin CRUD.
- Settings route exposes GET/POST. Settings has no module-owned migration in the inspected tree; persistence semantics need to be confirmed in its service implementation before claiming durable dynamic settings CRUD.
- Analytics routes expose dashboard and funnel report; query and aggregate tests exist.

### Not yet proven by this pass
- Every storefront view's actual controller → query → view-model → view mapping.
- All storefront activity event names, consent enforcement, deduplication, attribution, and failure isolation from page rendering.
- Pagination behavior on every creator/admin list, stable tie-breaker across all sort orders, and scoped count queries.
- Cache key composition/invalidation for public/private pages.
- Real MySQL production-like EXPLAIN/load behavior for all list endpoints.
- Full settings key inventory, persistence/versioning, and secret redaction at runtime.

## Priority blockers and TBD register

1. **Asset scanner/storage — BLOCKED:** tests prove quarantine and fail-closed paths with fakes, but production no-op scanner and local filesystem default were identified in the earlier audit. Real malware scanning and private S3-compatible storage must be configured and verified in staging.
2. **Payment provider — BLOCKED/TBD:** DEC-006 provider choice remains open. Fake gateway/HMAC tests are not provider sandbox proof.
3. **Finance policy — TBD/BLOCKED:** DEC-008 currency, DEC-010 commission, DEC-011 payout schedule/minimum/hold, DEC-012 refund/revocation, DEC-014 KYC/withholding remain owner decisions. No hardcoded policy should be inferred.
4. **Guest checkout — TBD:** DEC-009; current route is authenticated-only.
5. **License taxonomy — TBD:** DEC-013; template data-driven, no invented legal terms.
6. **Settings persistence — BLOCKED pending code-level service inspection:** no Settings-owned migration found. Confirm whether settings are static definitions, config overrides, or persisted DB values.
7. **Engagement — MISSING:** no module source, routes, migrations or module tests found on main. Scope wishlist/reviews/follow/collections and decide MVP vs defer.
8. **Staging/operations — BLOCKED:** real SMTP, queue operations, backups/restore, monitoring, production-like MySQL and k6 load evidence remain owner/staging gates.
9. **Documentation drift:** SDD Ledger's WAV-01 says suite was authored but not executed, while GitHub Actions #70 is green for audited commit. Update SDD Ledger/PROGRESS/CHECKPOINTS to distinguish CI verification from owner staging sign-off.

## Recommended next work order

1. Close P0 Asset scanner/storage and Payment provider sandbox.
2. Resolve finance and license business TBDs with signed decision records.
3. Implement or formally defer Engagement.
4. Inspect Settings service and persistence contract; add tests for update/version/audit/cache invalidation.
5. Complete route-by-route storefront and dashboard read audit: pagination, filters, sorting, cache, activity events, access scope.
6. Run clean MySQL migration and production-like query/load tests; record run IDs and artifacts.
7. Reconcile SDD Ledger, PROGRESS, CHECKPOINTS and TRACEABILITY with actual CI #70 evidence and owner sign-off.

## Limitations
This audit is based on GitHub main-branch tree, route files, traceability document, SDD ledger, progress document, and observed workflow runs. It is a first implementation-level pass, not a full source review of every PHP file or a production penetration/load test. A status of VERIFIED-CI is deliberately narrower than "production-ready".
