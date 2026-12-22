<?php

declare(strict_types=1);

namespace Modules\Engagement\Config;

/**
 * Engagement module business-rule constants (PRD v2.2 §6.11 ENG;
 * activated per ADR-0026, 2026-12-23).
 *
 * Plain final class, the single source of truth shared by the
 * application commands, the presentation validation rules and the tests
 * so the three can never drift (PromotionRules / CheckoutRules pattern).
 *
 * Scope decision (ADR-0026): verified-purchase reviews with
 * pre-moderation, own-review edit (pending only) + soft delete, review
 * reports with moderator resolution, per-product public listing + rating
 * summary (NOT materialized), and private-default wishlists with a
 * public-collection switch. No review replies, no incentivized reviews,
 * no social feeds.
 *
 * @covers ENG-001 ENG-002 ENG-003 ENG-004 ENG-005
 */
final class EngagementRules
{
    // ----------------------------------------------------------------
    // Reviews
    // ----------------------------------------------------------------

    /** Rating scale: whole stars 1..5 (ADR-0026 §3 — the summary lane's rating_1..rating_5 counts). */
    public const RATING_MIN = 1;
    public const RATING_MAX = 5;

    /** Review title length bound (nullable field). */
    public const REVIEW_TITLE_MAX_LENGTH = 120;

    /** Review body length floor/ceiling. */
    public const REVIEW_BODY_MIN_LENGTH = 10;
    public const REVIEW_BODY_MAX_LENGTH = 4000;

    /**
     * Duplicate-review policy (ADR-0026 §4): one review per
     * (buyer, product) — enforced by UNIQUE(buyer_id, product_id) on
     * `reviews` plus the concurrency regression test; the pre-insert
     * lookup is advisory only.
     */
    public const DUPLICATE_POLICY = 'one-review-per-buyer-product';

    // ----------------------------------------------------------------
    // Moderation
    // ----------------------------------------------------------------

    /** Moderation reason bound (rejection/suspension/report resolution). */
    public const MODERATION_REASON_MAX_LENGTH = 500;

    /** Moderation queue page size (bounded reads). */
    public const MODERATION_PAGE_SIZE = 20;

    /** Reviewer display-name column length (projection join label). */
    public const REVIEWER_LABEL_MAX_LENGTH = 191;

    // ----------------------------------------------------------------
    // Reports
    // ----------------------------------------------------------------

    /** Report reason (required) and details (optional) bounds. */
    public const REPORT_REASON_MAX_LENGTH = 200;
    public const REPORT_DETAILS_MAX_LENGTH = 2000;

    // ----------------------------------------------------------------
    // Wishlists
    // ----------------------------------------------------------------

    /** Wishlist name length bound. */
    public const WISHLIST_NAME_MAX_LENGTH = 120;

    /** Owner wishlist list page size. */
    public const WISHLIST_PAGE_SIZE = 20;

    /** Public wishlist item page size. */
    public const WISHLIST_ITEM_PAGE_SIZE = 24;

    /** Public reviews page size (product review listing). */
    public const REVIEWS_PAGE_SIZE = 10;
}
