<?php

declare(strict_types=1);

namespace Common\Authorization;

/**
 * Single source of truth for permission keys and default role grants
 * (mirrors docs/permission-matrix.md, PRD §3.3).
 *
 * Deny-by-default: a permission not granted to the actor's groups is denied.
 * Used by: Identity seeds, Authorizer, UI capability flags.
 */
final class Permissions
{
    // ---- Public storefront -------------------------------------------------
    public const CATALOG_PUBLIC_READ = 'catalog.public.read';

    // ---- Catalog ------------------------------------------------------------
    public const CATALOG_PRODUCTS_MANAGE = 'catalog.products.manage';
    public const CATALOG_PRODUCTS_VIEW_OWN = 'catalog.products.view-own';
    public const CATALOG_TAXONOMY_MANAGE = 'catalog.taxonomy.manage';
    public const CATALOG_COLLECTIONS_MANAGE = 'catalog.collections.manage';

    // ---- Moderation ---------------------------------------------------------
    public const MODERATION_PRODUCTS_DECIDE = 'moderation.products.decide';
    public const MODERATION_PRODUCTS_SUSPEND = 'moderation.products.suspend';

    // ---- Creator ------------------------------------------------------------
    public const CREATOR_APPLICATIONS_DECIDE = 'creator.applications.decide';
    public const CREATOR_SELF_READ = 'creator.self.read';

    // ---- Commerce -----------------------------------------------------------
    public const ORDERS_SELF_READ = 'orders.self.read';
    public const ORDERS_ANY_READ = 'orders.any.read';
    public const CHECKOUT_EXECUTE = 'checkout.execute';
    public const ENTITLEMENTS_SELF_READ = 'entitlements.self.read';
    public const DOWNLOADS_REQUEST = 'downloads.request';

    // ---- Finance ------------------------------------------------------------
    public const FINANCE_LEDGER_READ = 'finance.ledger.read';
    public const FINANCE_PAYOUTS_REQUEST = 'finance.payouts.request';
    public const FINANCE_PAYOUTS_APPROVE = 'finance.payouts.approve';
    public const FINANCE_REFUNDS_PROCESS = 'finance.refunds.process';

    // ---- Promotion -----------------------------------------------------------
    public const PROMOTIONS_COUPONS_MANAGE = 'promotions.coupons.manage';

    // ---- Engagement (ADR-0026: reviews & wishlist post-MVP activation) ------
    public const ENGAGEMENT_REVIEWS_MODERATE = 'engagement.reviews.moderate';

    // ---- Admin --------------------------------------------------------------
    public const ADMIN_USERS_MANAGE = 'admin.users.manage';
    public const ADMIN_SETTINGS_MANAGE = 'admin.settings.manage';
    public const MARKETPLACE_MODE_REQUEST = 'marketplace.mode.request';
    public const MARKETPLACE_MODE_APPROVE = 'marketplace.mode.approve';
    public const ADMIN_AUDIT_READ = 'admin.audit.read';
    public const ANALYTICS_READ = 'analytics.read';

    // ---- Assets -------------------------------------------------------------
    public const ASSETS_UPLOAD = 'assets.upload';
    public const NOTIFICATION_TEMPLATES_MANAGE = 'notification.templates.manage';

    // ---- Localization (D06-BUILD-01, DEC-022) ------------------------------
    public const LOCALIZATION_FX_RATES_MANAGE = 'localization.fx-rates.manage';

    // ---- Content (D05-BUILD-01, CNT-001/CNT-002) ----------------------------
    // ONE manage permission — the author/editor/publisher role separation is
    // DEC-021 policy (OPEN, staged); admin's '*' wildcard already covers this.
    public const CONTENT_ARTICLES_MANAGE = 'content.articles.manage';

    /** All permission keys (validation surface for seeds/registrars). */
    public const ALL = [
        self::CATALOG_PUBLIC_READ,
        self::CATALOG_PRODUCTS_MANAGE,
        self::CATALOG_PRODUCTS_VIEW_OWN,
        self::CATALOG_TAXONOMY_MANAGE,
        self::CATALOG_COLLECTIONS_MANAGE,
        self::MODERATION_PRODUCTS_DECIDE,
        self::MODERATION_PRODUCTS_SUSPEND,
        self::CREATOR_APPLICATIONS_DECIDE,
        self::CREATOR_SELF_READ,
        self::ORDERS_SELF_READ,
        self::ORDERS_ANY_READ,
        self::CHECKOUT_EXECUTE,
        self::ENTITLEMENTS_SELF_READ,
        self::DOWNLOADS_REQUEST,
        self::FINANCE_LEDGER_READ,
        self::FINANCE_PAYOUTS_REQUEST,
        self::FINANCE_PAYOUTS_APPROVE,
        self::FINANCE_REFUNDS_PROCESS,
        self::ADMIN_USERS_MANAGE,
        self::ADMIN_SETTINGS_MANAGE,
        self::MARKETPLACE_MODE_REQUEST,
        self::MARKETPLACE_MODE_APPROVE,
        self::ADMIN_AUDIT_READ,
        self::ANALYTICS_READ,
        self::ASSETS_UPLOAD,
        self::NOTIFICATION_TEMPLATES_MANAGE,
        self::LOCALIZATION_FX_RATES_MANAGE,
        self::CONTENT_ARTICLES_MANAGE,
        self::PROMOTIONS_COUPONS_MANAGE,
        self::ENGAGEMENT_REVIEWS_MODERATE,
    ];

    /**
     * Default group grants (mirrors docs/permission-matrix.md).
     * The '*' wildcard inside a group's array grants everything (admin only).
     */
    public const GROUP_MATRIX = [
        'buyer' => [
            self::CATALOG_PUBLIC_READ,
            self::ORDERS_SELF_READ,
            self::CHECKOUT_EXECUTE,
            self::ENTITLEMENTS_SELF_READ,
            self::DOWNLOADS_REQUEST,
        ],
        'creator' => [
            self::CATALOG_PUBLIC_READ,
            self::CATALOG_PRODUCTS_MANAGE,
            self::CATALOG_PRODUCTS_VIEW_OWN,
            self::CREATOR_SELF_READ,
            self::ASSETS_UPLOAD,
            self::FINANCE_PAYOUTS_REQUEST,
            self::ORDERS_SELF_READ,
            self::CHECKOUT_EXECUTE,
            self::ENTITLEMENTS_SELF_READ,
            self::DOWNLOADS_REQUEST,
        ],
        'moderator' => [
            self::CATALOG_PUBLIC_READ,
            self::MODERATION_PRODUCTS_DECIDE,
            self::MODERATION_PRODUCTS_SUSPEND,
            self::CREATOR_APPLICATIONS_DECIDE,
            self::CATALOG_TAXONOMY_MANAGE,
            self::CATALOG_COLLECTIONS_MANAGE,
            self::ENGAGEMENT_REVIEWS_MODERATE,
        ],
        'finance' => [
            self::CATALOG_PUBLIC_READ,
            self::ORDERS_ANY_READ,
            self::FINANCE_LEDGER_READ,
            self::FINANCE_REFUNDS_PROCESS,
            self::FINANCE_PAYOUTS_APPROVE,
            self::ADMIN_AUDIT_READ,
            self::ANALYTICS_READ,
        ],
        'admin' => ['*'],
    ];
}
