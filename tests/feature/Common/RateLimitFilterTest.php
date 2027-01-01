<?php

declare(strict_types=1);

namespace Tests\Feature\Common;

use Common\Filter\RateLimitFilter;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\TestCase;

/**
 * PRD §14.1 rate-limit lane (session-13 security harness,
 * docs/audit/handoff/SECURITY-HARNESS.md layer F "Abuse"): the
 * Common\Filter\RateLimitFilter throttles the auth surface and sensitive
 * actions by token bucket. Feature-level proof on two wirings:
 *
 *  - POST /auth/login (ratelimit:10,60): the first 10 attempts reach the
 *    controller (non-429 responses), the 11th is rejected with 429 +
 *    Retry-After BEFORE the controller; after the bucket is reset the
 *    route serves requests again (the limiter is a gate, not a ban).
 *  - POST /catalog/specimens/interaction (ratelimit:30,60): the beacon
 *    bucket blocks at the 31st request.
 *
 * The throttle cache is PROCESS/FILE shared (FileHandler), so both setUp
 * and tearDown reset every plausible bucket key (IP x path-variant) to
 * keep this lane isolated from — and harmless to — every other lane.
 *
 * @covers PRD-14.1
 */
final class RateLimitFilterTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate    = true;
    protected $migrateOnce = true;
    protected $refresh    = false;
    protected $namespace  = null;

    private const LOGIN_PATH  = 'auth/login';
    private const BEACON_PATH = 'catalog/specimens/interaction';

    /** PM-RIDER-03 (PM5 §2.4): the auth POST surfaces that had no lane. */
    private const REGISTER_PATH = 'auth/register';
    private const FORGOT_PATH   = 'auth/forgot';
    private const RESET_PATH    = 'auth/reset';

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetBuckets();
    }

    protected function tearDown(): void
    {
        $this->resetBuckets();

        parent::tearDown();
    }

    public function testLoginSurfaceBlocksAfterCapacityAndRecoversAfterReset(): void
    {
        $params = ['email' => 'nobody@example.test', 'password' => 'wrong-password'];

        $statuses = [];

        for ($attempt = 1; $attempt <= 11; $attempt++) {
            $response = $this->withHeaders($this->csrfHeader())
                ->post(self::LOGIN_PATH, $params);

            // TestResponse only proxies DOM helpers via __call (null for
            // everything else); read the underlying response.
            $statuses[] = $response->response()->getStatusCode();
        }

        // Capacity 10: the first ten reach the controller (any auth
        // outcome — here a credential-failure redirect — but NOT 429).
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->assertNotSame(
                429,
                $statuses[$attempt],
                "attempt " . ($attempt + 1) . " must reach the controller, got {$statuses[$attempt]}",
            );
        }

        // The 11th is throttled BEFORE the controller.
        $this->assertSame(429, $statuses[10], '11th login attempt must be throttled');


        // The limiter is a rolling gate, not a ban: after the bucket
        // reset the route serves requests again (regression guard against
        // an accidentally permanent block).
        $this->resetBuckets();

        $response = $this->withHeaders($this->csrfHeader())
            ->post(self::LOGIN_PATH, $params);

        $this->assertNotSame(429, $response->response()->getStatusCode());
    }

    public function testThrottledResponseCarriesRetryAfterHeaderAndBody(): void
    {
        $params = ['email' => 'nobody@example.test', 'password' => 'wrong-password'];

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withHeaders($this->csrfHeader())->post(self::LOGIN_PATH, $params);
        }

        $response = $this->withHeaders($this->csrfHeader())
            ->post(self::LOGIN_PATH, $params);

        $response->assertStatus(429);

        $this->assertNotSame(
            '',
            $response->response()->getHeaderLine('Retry-After'),
            'Retry-After header must be present',
        );
        $this->assertGreaterThanOrEqual(1, (int) $response->response()->getHeaderLine('Retry-After'));
        $this->assertSame('Too Many Requests', (string) $response->response()->getBody());
    }

    public function testSpecimenBeaconBucketBlocksAfterItsOwnCapacity(): void
    {
        $payload = ['product_id' => '42', 'kind' => 'text'];

        $lastStatus = null;

        // 30 beacons fit the bucket (any controller outcome — 204/400 —
        // but not 429); the 31st is throttled.
        for ($attempt = 1; $attempt <= 31; $attempt++) {
            $response = $this->withHeaders($this->csrfHeader())
                ->post(self::BEACON_PATH, $payload);

            $lastStatus = $response->response()->getStatusCode();
        }

        $this->assertSame(429, $lastStatus, '31st beacon must be throttled (capacity 30)');
    }

    /**
     * @return array<string, string>
     */
    /**
     * PM-RIDER-03 (PM-AUD-05 §2.4, 2027-01-01): the register/forgot/reset
     * POST surfaces carried the ratelimit:10,60 filter since the module
     * landed, but only LOGIN had a lane — capacity blocked at the 11th
     * attempt, BEFORE the controller.
     */
    public function testTheAuthPostSurfacesBlockAtCapacityToo(): void
    {
        foreach ([
            [self::REGISTER_PATH, ['email' => 'nobody@example.test', 'username' => 'nobody', 'password' => 'Secret1234!']],
            [self::FORGOT_PATH, ['email' => 'nobody@example.test']],
            [self::RESET_PATH, ['token' => 'deadbeef', 'email' => 'nobody@example.test', 'password' => 'Secret1234!']],
        ] as [$path, $params]) {
            $statuses = [];

            for ($attempt = 1; $attempt <= 11; $attempt++) {
                $response = $this->withHeaders($this->csrfHeader())->post($path, $params);

                $statuses[] = $response->response()->getStatusCode();
            }

            for ($attempt = 0; $attempt < 10; $attempt++) {
                $this->assertNotSame(
                    429,
                    $statuses[$attempt],
                    $path . ' attempt ' . ($attempt + 1) . ' must reach the controller, got ' . $statuses[$attempt],
                );
            }

            $this->assertSame(429, $statuses[10], $path . ' 11th attempt must be throttled BEFORE the controller');
        }
    }

    private function csrfHeader(): array
    {
        return ['X-CSRF-TOKEN' => csrf_hash()];
    }

    /**
     * Delete every plausible throttle bucket for the two tested paths.
     * The filter keys by client IP + request path; feature requests
     * carry no REMOTE_ADDR (0.0.0.0) while some lanes construct
     * 127.0.0.1, and the URI path may resolve with or without the
     * leading slash AND via the index.php front controller
     * ('/index.php/auth/login' — how CI4 feature tests route) — clear
     * every plausible shape for both routes so this lane is isolated
     * from, and harmless to, every other lane (the throttle cache is
     * the process-shared MockCache in tests).
     */
    private function resetBuckets(): void
    {
        // The shared Throttler memoizes the cache instance it was built
        // with: CIUnitTestCase swaps the (Mock)Cache service per test, so
        // a throttler built in an EARLIER test keeps writing buckets to a
        // STALE cache instance that this lane can no longer see or clean
        // — the residue then throttles later beacon/login lanes. Drop the
        // shared throttler too, so every request in the NEXT test
        // re-resolves it over the current cache (same pattern the base
        // TestCase uses for authorizer/actorContext).
        \Config\Services::resetSingle('throttler');

        foreach ([self::LOGIN_PATH, self::BEACON_PATH, self::REGISTER_PATH, self::FORGOT_PATH, self::RESET_PATH] as $path) {
            foreach (['0.0.0.0', '127.0.0.1'] as $ip) {
                foreach ([$path, '/' . $path, 'index.php/' . $path, '/index.php/' . $path] as $pathShape) {
                    cache()->delete(
                        'throttler_' . RateLimitFilter::bucketKey($ip, $pathShape),
                    );
                }
            }
        }
    }
}
