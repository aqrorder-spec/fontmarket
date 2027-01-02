<?php

declare(strict_types=1);

namespace Modules\Tax\Domain;

/**
 * The marketplace tax policy (D17-BUILD-01, 2027-01-02; DEC-026 amended
 * with the owner-supplied rate, verbatim "Tarif tax 11%").
 *
 * RATE_BPS = 1100 — the owner-supplied rate (the Indonesian PPN rate),
 * decided in the owner's dialog 2027-01-02; it supersedes the former
 * zero-tax TBD posture (the deleted CheckoutRules::TAX_MINOR_DEFAULT).
 * The rate is CURRENCY-AGNOSTIC by the single-rate directive: it applies
 * to every checkout in the order's own currency and minor units —
 * jurisdiction/nexus scoping is a future owner refinement, never
 * inferred here (the DO-NOT-IMPLEMENT list stands).
 *
 * The compute is exact integer math (PRD §6.9 no-float) with FLOOR
 * semantics (intdiv) — the ADR-0024 commission percentBps precedent:
 * "integer division semantics (floor, no invented rounding-up policy)".
 * A rate change rides a code change with its own lanes; the future
 * effective-dated snapshot table (the discovery's proposed design)
 * plugs in through ResolveTaxRate when the first rate CHANGE exists.
 *
 * @covers TAX-001 DEC-026
 */
final class TaxPolicy
{
    /** The owner-supplied rate: 11% (1100 basis points). */
    public const RATE_BPS = 1100;

    /**
     * The tax share of a post-discount paid base (minor units), exact
     * and floored: intdiv(base × 1100, 10000).
     *
     * The base is the buyer's merchandise payment (subtotal − discount);
     * the platform fee is excluded (DEC-010 FEE=0 posture). The
     * confirm-time value is what locks into checkout_sessions/orders
     * — the order's own tax_minor IS the locked snapshot (TAX-001).
     */
    public static function taxMinorFor(int $baseMinor): int
    {
        if ($baseMinor < 0) {
            throw new \InvalidArgumentException(
                'The tax base must be non-negative (post-discount subtotal, minor units).',
            );
        }

        return intdiv($baseMinor * self::RATE_BPS, 10000);
    }

    /**
     * The current effective rate (bps) — the seam the future
     * effective-dated rate snapshots resolve through (today: the single
     * owner-supplied constant).
     */
    public static function currentRateBps(): int
    {
        return self::RATE_BPS;
    }
}
