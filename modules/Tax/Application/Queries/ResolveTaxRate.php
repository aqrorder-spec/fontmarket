<?php

declare(strict_types=1);

namespace Modules\Tax\Application\Queries;

use Modules\Tax\Domain\TaxPolicy;

/**
 * The Tax read contract consumed by Checkout (D17-BUILD-01; the
 * discovery report's allowed direction — Checkout/Payment/Finance
 * consume Tax read contracts, Tax never calls into them).
 *
 * Today it answers the single owner-supplied rate (1100 bps); when the
 * first rate CHANGE exists, the effective-dated snapshot table plugs in
 * HERE (the Localization ResolveFxRate shape) without touching any
 * consumer — the seam exists so that day is a Tax-internal change.
 *
 * @covers TAX-001 DEC-026
 */
final class ResolveTaxRate
{
    /**
     * @return int the current effective rate, basis points
     */
    public function handle(): int
    {
        return TaxPolicy::currentRateBps();
    }
}
