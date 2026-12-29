<?php

declare(strict_types=1);

namespace Tests\Architecture;

use CodeIgniter\Router\RouteCollection;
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
        // The unit harness never routes a request — the shared
        // service('routes') collection stays EMPTY. Materialize the
        // REGISTERED table the way the aggregator does: a fresh
        // collection + the Checkout module's routes file (the
        // PaymentRoutesGatingTest idiom).
        $routes = new RouteCollection(service('locator'), new \Config\Modules(), new \Config\Routing());

        (static function () use ($routes): void {
            require ROOTPATH . 'modules/Checkout/Config/Routes.php';
        })();

        // The options table keys the TRANSLATED pattern ((:segment) is
        // rewritten to ([^/]+) at registration) — the registered form,
        // never a hardcoded copy of the source pattern.
        $filters = $routes->getFiltersForRoute('checkout/sessions/([^/]+)/coupon', 'POST');

        self::assertContains(
            'ratelimit:10,60',
            $filters,
            'PM5-PRO-04(b): the coupon apply route is rate-limited exactly like the confirm route (ratelimit:10,60): '
            . 'filters observed: ' . json_encode($filters),
        );
    }
}
