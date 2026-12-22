<?php

declare(strict_types=1);

namespace Tests\Feature\Common;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\TestCase;

/**
 * HTTP hardening headers (SECURITY-HARNESS layer F; E2E-ESC "Headers: P1"):
 * the global `secureheaders` after-filter (app/Config/Filters.php globals)
 * must dress every response with the framework's hardening baseline —
 * X-Frame-Options SAMEORIGIN (clickjacking), X-Content-Type-Options
 * nosniff (MIME sniffing) and Referrer-Policy same-origin. Production
 * cookie flags / HSTS ride on the owner staging posture (HTTPS-terminated
 * deployment) — recorded as owner evidence, not asserted here.
 *
 * @covers PRD-14.1
 */
final class SecureHeadersTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    public function testPublicPageCarriesHardeningHeaders(): void
    {
        $response = $this->get('/');

        $response->assertOK();

        $expected = [
            'X-Frame-Options'        => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy'        => 'same-origin',
        ];

        foreach ($expected as $header => $value) {
            $response->assertHeader($header, $value);
        }
    }
}
