<?php

namespace Config;

use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\Cors;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;
use CodeIgniter\Shield\Filters\SessionAuth;
use App\Filters\NoAuth;
use Common\Filter\ActorContextFilter;
use Common\Filter\MaintenanceFilter;
use Common\Filter\RateLimitFilter;

/**
 * Filters Configuration (FontMarket).
 *
 * - Stock required filters are kept (forcehttps, pagecache, performance, toolbar).
 * - CSRF is globally enabled EXCEPT server-to-server webhook endpoints,
 *   which are protected by provider signature verification (PRD §14.1 L4).
 * - `actorcontext` builds the request-scoped ActorContext + permission
 *   snapshot exactly once per request (PRD §27.5, RBAC-REQ-01).
 * - Shield session/noauth aliases are used by module route groups.
 */
class Filters extends BaseFilters
{
    /**
     * Configures aliases for filter classes.
     *
     * @var array<string, class-string|list<class-string>>
     */
    public array $aliases = [
        'csrf'          => CSRF::class,
        'toolbar'       => DebugToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'cors'          => Cors::class,
        'forcehttps'    => ForceHTTPS::class,
        'pagecache'     => PageCache::class,
        'performance'   => PerformanceMetrics::class,
        // Shield (installed at owner `composer install`)
        'session'       => SessionAuth::class,
        'noauth'        => NoAuth::class,
        // FontMarket shared kernel
        'actorcontext'  => ActorContextFilter::class,
        // Route-level rate limiting (PRD §14.1; session-13 security
        // harness) — wired per route as 'ratelimit:capacity,window'.
        'ratelimit'     => RateLimitFilter::class,
        // Maintenance-mode gate (SET-001 wave 4; PRD §6.14/§13.2
        // Marketplace.maintenanceMode) — URI-pattern-wired below.
        'maintenance'   => MaintenanceFilter::class,
    ];

    /**
     * Special required filters (framework functionality).
     *
     * @var array{before: list<string>, after: list<string>}
     */
    public array $required = [
        'before' => [
            'forcehttps', // Force Global Secure Requests
            'pagecache',  // Web Page Caching
        ],
        'after' => [
            'pagecache',   // Web Page Caching
            'performance', // Performance Metrics
            'toolbar',     // Debug Toolbar
        ],
    ];

    /**
     * Filters applied to every request.
     *
     * @var array{
     *     before: array<string, array{except: list<string>|string}>|list<string>,
     *     after: array<string, array{except: list<string>|string}>|list<string>
     * }
     */
    public array $globals = [
        'before' => [
            'csrf' => ['except' => ['webhooks/*']],
            'actorcontext',
        ],
        'after' => [
            'secureheaders',
        ],
    ];

    /**
     * Filters per HTTP method.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * Route-pattern bindings are declared per module route group
     * (`'filter' => 'session'` etc.), not globally here — EXCEPT the
     * maintenance gate: one pattern wiring covers every shopping surface
     * without touching each module's route file (SET-001 wave 4).
     *
     * Shopping surfaces (the catalog's own switch description: "When
     * on, the storefront shows the maintenance page instead of shopping
     * routes"): storefront browsing (catalog/* incl. the public
     * product-review reads), public search, the cart, checkout, public
     * creator stores, and the home page. Admin/auth/account stay
     * reachable so the operator can turn the mode back off.
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [
        'maintenance' => [
            'before' => [
                '',
                'catalog',
                'catalog/*',
                'search',
                'search/*',
                'cart',
                'cart/*',
                'checkout',
                'checkout/*',
                'creators',
                'creators/*',
            ],
        ],
    ];
}
