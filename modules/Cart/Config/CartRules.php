<?php

declare(strict_types=1);

namespace Modules\Cart\Config;

/**
 * Cart module business-rule constants (CHK-003/005/006) — plain final class,
 * the single source of truth shared by the application commands and the
 * presentation-layer validation rules so the two can never drift.
 *
 * Values marked TBD are DEC-008 discipline: the PRD fixes no business rule
 * for them, so a conservative default is recorded here and revisited by the
 * product owner — no rule was invented elsewhere in the module.
 *
 * @covers CHK-003 CHK-005 CHK-006
 */
final class CartRules
{
    /** Minimum stored quantity per cart item (update-to-0 deletes). */
    public const QUANTITY_MIN = 1;

    /** Maximum stored quantity per cart item (upsert saturates at this cap). */
    public const QUANTITY_MAX = 99;

    /**
     * Cart TTL in seconds (CHK-006 cleanup cutoff). TBD (PRD-silent):
     * conservative 30-day default recorded here for the owner to revisit.
     */
    public const CART_TTL_SECONDS = 2592000;

    /**
     * Maximum carts deleted per cleanup run (bounded batches; repeated runs
     * drain the rest). TBD (PRD-silent) operational bound.
     */
    public const CLEANUP_BATCH = 100;
}
