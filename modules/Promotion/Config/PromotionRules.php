<?php

declare(strict_types=1);

namespace Modules\Promotion\Config;

/**
 * Promotion module business-rule constants (PRD §6.10 MKT; approved for
 * the Phase-6 batch 2026-12-21 — "Coupon/promotion bila disetujui").
 *
 * Plain final class, the single source of truth shared by the application
 * commands, the admin presentation validation rules and the tests so the
 * three can never drift (CheckoutRules / CartRules pattern).
 *
 * Scope decision (ADR-0019): the coupon CORE — code redemption at
 * checkout with server-side validation, usage limits, window, minimum
 * cart and eligible-license rules, order-snapshot storage. Campaign
 * landing pages, abandoned-cart notifications and referral/affiliate
 * tracking stay post-MVP (PRD §6.10 broader list; not approved).
 *
 * @covers MKT-001 MKT-002 MKT-003
 */
final class PromotionRules
{
    /** Coupon code column length (VARCHAR(32); admin-authored, buyer-typed). */
    public const CODE_MAX_LENGTH = 32;

    /**
     * Coupon code shape: uppercase letters + digits + dashes (stored and
     * compared normalized to uppercase; typed case never matters).
     */
    public const CODE_PATTERN = '/^[A-Z0-9-]+$/';

    /** Discount type column length ('percentage'|'fixed'). */
    public const DISCOUNT_TYPE_MAX_LENGTH = 16;

    /** Discount type discriminators (stored in the discount_type column). */
    public const TYPE_PERCENTAGE = 'percentage';
    public const TYPE_FIXED = 'fixed';

    /** Percentage bounds: 1..100 whole percent points (integer minor math only). */
    public const PERCENTAGE_MIN = 1;
    public const PERCENTAGE_MAX = 100;

    /** Fixed-discount bound (minor units): a discount larger than any plausible cart is an input error. */
    public const FIXED_VALUE_MAX = 100_000_000;

    /**
     * Per-user usage window note (MKT-002): usage_limit_per_user counts
     * PLACED orders carrying the coupon (coupon_redemptions rows keyed
     * UNIQUE by order id) — an unpaid-but-placed order consumes its
     * redemption slot; conservative by design and documented in ADR-0019.
     */

    /** Eligible-license template list JSON column (null = every license type eligible). */
    public const ELIGIBLE_TEMPLATES_COLUMN = 'eligible_license_templates';

    /** Admin list page size (bounded reads; deterministic ordering). */
    public const ADMIN_PAGE_SIZE = 20;

    /** Redemption ledger page size. */
    public const REDEMPTION_PAGE_SIZE = 25;
}
