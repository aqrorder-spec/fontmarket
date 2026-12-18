<?php

declare(strict_types=1);

namespace Modules\Cart\Config;

/**
 * Cart module business-rule constants (CHK-003/005/006) — plain final class,
 * injection-free (CONVENTIONS.md). TBD discipline: cart TTL + mixed-currency
 * policy are DEC-008-adjacent product decisions, marked, never invented.
 *
 * @covers CHK-003 CHK-005 CHK-006
 */
final class CartRules
{
    /** Minimum per-item quantity (CHK-003). */
    public const QUANTITY_MIN = 1;

    /** Maximum per-item quantity (CHK-003 acceptance). */
    public const QUANTITY_MAX = 99;

    /** Cart idle TTL in seconds before cleanup eligibility (CHK-006; 30 days — TBD PRD-silent). */
    public const CART_TTL_SECONDS = 2592000;

    /** Cleanup batch size per run (CHK-006 — idempotent, bounded). */
    public const CLEANUP_BATCH = 100;

    /**
     * Single-currency cart guard (PRD-silent; conservative default).
     * A cart whose items resolve to a different currency is rejected
     * (CurrencyMismatch) instead of silently mixing currencies.
     * Mixed-currency carts = TBD product decision (DEC-008).
     */
    public const ENFORCE_SINGLE_CURRENCY = true;
}
