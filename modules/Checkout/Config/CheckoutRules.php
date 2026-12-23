<?php

declare(strict_types=1);

namespace Modules\Checkout\Config;

/**
 * Checkout module business-rule constants (CHK-001..004) — plain final
 * class, the single source of truth shared by the application commands,
 * the expiry scheduler and the presentation validation rules so the three
 * can never drift (CartRules / OrderRules pattern).
 *
 * Values marked TBD are DEC-008/DEC-010 discipline: the PRD fixes no
 * business rule for them, so a conservative default is recorded here for
 * the product owner to revisit — no rule was invented elsewhere in the
 * module.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CheckoutRules
{
    /**
     * Checkout session TTL in seconds (the expires_at anchor and the
     * checkout:expire-sessions cutoff). TBD (PRD-silent; payment-window
     * aligned — OrderRules::PAYMENT_WINDOW_SECONDS is likewise TBD):
     * conservative 24h placeholder until ratification.
     */
    public const SESSION_TTL_SECONDS = 86400;

    /**
     * Order-level discount share default (minor units). TBD DEC-010:
     * the Promotion module lands post-MVP; checkout discounts nothing.
     */
    public const DISCOUNT_MINOR_DEFAULT = 0;

    /**
     * F-03 (financial P0 wave): the ACTIVE coupon funding policy —
     * 'platform' (ADR-0019, ACCEPTED 2026-12-21: the platform absorbs
     * the buyer discount; item-level creator payables stay on the
     * UNDISCOUNTED basis and the Finance settlement books the subsidy
     * as an explicit promotion_expense leg). A coupon evaluation whose
     * snapshot carries any OTHER funding source is REFUSED at confirm —
     * never silently treated as a different policy.
     */
    public const COUPON_FUNDING_SOURCE = 'platform';

    /**
     * Order-level platform fee share default (minor units). TBD DEC-010:
     * the FIN-001 commission policy records its snapshot basis later.
     */
    public const FEE_MINOR_DEFAULT = 0;

    /**
     * Order-level tax share default (minor units). TBD DEC-008: tax
     * policy is deferred; the MVP taxes nothing.
     */
    public const TAX_MINOR_DEFAULT = 0;

    /** Session ref column length ("CO-" + 22 base62 chars = 24; headroom to 32). */
    public const SESSION_REF_MAX_LENGTH = 32;

    /** Session ref scheme prefix (opaque, server-generated only). */
    public const SESSION_REF_PREFIX = 'CO-';

    /** Status column length (initiated/confirmed/completed/abandoned/failed). */
    public const STATUS_MAX_LENGTH = 32;

    /** Idempotency key column length (VARCHAR(191), UNIQUE — CHK-004). */
    public const IDEMPOTENCY_KEY_MAX_LENGTH = 191;

    /** Payment attempt reference column length (VARCHAR(64)). */
    public const PAYMENT_ATTEMPT_REF_MAX_LENGTH = 64;

    /**
     * Maximum sessions abandoned per expiry run (bounded batches;
     * repeated runs drain the rest — mirrors CartRules::CLEANUP_BATCH).
     */
    public const EXPIRE_BATCH_LIMIT = 100;
}
