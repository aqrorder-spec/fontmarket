<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-PRO-04b): the coupon apply route carries the
 * confirm route's rate limit (10 / 60 s — PRD §14.1 sensitive actions; the
 * coupon lane is a buyer-facing code-probing surface: an unthrottled
 * apply route lets a buyer enumerate codes at network speed).
 *
 * Reads the REGISTERED route table (service('routes') materializes every
 * module's routes file), never a hardcoded copy — a new environment
 * cannot drift from the lane.
 *
 * @covers PM5-PRO-04
 */
final class CouponApplyRateLimitTest extends TestCase
{
    public function testTheApplyRouteCarriesTheConfirmRoutesRateLimit(): void
    {
        $routes = service('routes');

        $filters = $routes->getFiltersForRoute('checkout/sessions/(:segment)/coupon', 'POST');

        self::assertContains(
            'ratelimit:10,60',
            $filters,
            'PM5-PRO-04(b): the coupon apply route is rate-limited exactly like the confirm route (ratelimit:10,60): '
            . 'filters observed: ' . json_encode($filters),
        );
    }
}
