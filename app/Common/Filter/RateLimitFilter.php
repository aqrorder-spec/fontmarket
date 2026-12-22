<?php

declare(strict_types=1);

namespace Common\Filter;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Throttle\Throttler;

/**
 * Route-level rate limiting filter (PRD §14.1 line 1101: "Rate limit login,
 * password reset, registration, dan sensitive actions"; §14.3 threat-model
 * account-takeover/bot rows; SECURITY-HARNESS layer F "Abuse" — session-13
 * security-harness batch, docs/audit/handoff/SECURITY-HARNESS.md).
 *
 * Token-bucket limiter over the framework Throttler + the shared cache
 * backend (array handler in tests, file/Redis in production per ADR-0018
 * cache posture). Wired per route with filter arguments:
 *
 *     ['filter' => 'ratelimit:10,60']  // capacity 10, refill window 60 s
 *
 * Arguments are STRINGS when parsed from the route string (CI4 splits on
 * ':' and ','), so both string and int argument shapes are accepted.
 *
 * LIMIT NUMBERS ARE SECURITY-ENGINEERING DEFAULTS, not business policy:
 * they are deliberately conservative, do not encode any pricing/terms
 * decision (TBD protection), and are per-deployment configurable by
 * editing the route filter arguments. The bucket key is
 * ip|lowercased-path so each distinct endpoint (and each distinct
 * download entitlement path) holds its own bucket — a single client
 * cannot exhaust one endpoint's budget by hammering another.
 *
 * Response on block: 429 with a Retry-After header (seconds until the
 * next token) and a plain-text body — no stack trace, no route detail.
 */
final class RateLimitFilter implements FilterInterface
{
    /**
     * Fallback capacity when the route provides no arguments.
     * Every production wiring passes explicit arguments; this default only
     * guards accidental bare 'ratelimit' usage.
     */
    public const DEFAULT_CAPACITY = 10;

    /** Fallback refill window (seconds) when no arguments provided. */
    public const DEFAULT_WINDOW = 60;

    /**
     * Throttle-bucket cache key for the given client IP + request path.
     * Charset is deliberately restricted (no ':'/'/'/'|' — the cache config
     * reserves some of those and the FileHandler throws on them), so the
     * key is portable across every handler. Public + static so tests (and
     * ops runbooks) can reset a bucket via cache()->delete('throttler_'
     * . key) — the Throttler prefixes its own 'throttler_' namespace.
     */
    public static function bucketKey(string $ip, string $path): string
    {
        $slug = strtolower($ip . '|' . $path);

        return 'fm-rl-' . strtr($slug, ['|' => '-', '/' => '-', ':' => '-']);
    }

    /**
     * @param list<string>|null $arguments ['10', '60'] from 'ratelimit:10,60'
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        $capacity = self::DEFAULT_CAPACITY;
        $window   = self::DEFAULT_WINDOW;

        if (is_array($arguments) && $arguments !== []) {
            $capacity = (int) ($arguments[0] ?? $capacity);
            $window   = max(1, (int) ($arguments[1] ?? $window));
        }

        if ($capacity < 1) {
            $capacity = 1;
        }

        $key = self::bucketKey(
            $request->getIPAddress(),
            (string) $request->getUri()->getPath(),
        );

        $throttler = service('throttler');

        assert($throttler instanceof Throttler);

        if (! $throttler->check($key, $capacity, $window)) {
            $response = service('response');

            assert($response instanceof ResponseInterface);

            $retryAfter = max(1, $throttler->getTokenTime());

            return $response
                ->setStatusCode(429)
                ->setHeader('Retry-After', (string) $retryAfter)
                ->setBody('Too Many Requests');
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // No post-processing: rate limiting is a pre-controller gate.
    }
}
