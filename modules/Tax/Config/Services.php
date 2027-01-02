<?php

declare(strict_types=1);

namespace Modules\Tax\Config;

/**
 * Tax module services (D17-BUILD-01, 2027-01-02). register() is invoked
 * once at pre_system by app/Config/Services::registerModules(). The
 * module is CONSUME-ONLY in this slice: its read contract is the pure
 * Domain policy (Checkout computes through TaxPolicy directly — the
 * rate is code-decided, no state), so register() registers nothing on
 * the dispatcher (the emit-only Localization precedent).
 */
final class Services
{
    public static function register(): void
    {
        // Consume-only module: no dispatcher subscriptions, no shared state.
    }

    public static function resolveTaxRate(bool $getShared = true): \Modules\Tax\Application\Queries\ResolveTaxRate
    {
        return new \Modules\Tax\Application\Queries\ResolveTaxRate();
    }
}
