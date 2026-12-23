<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Settings\Config\Services as SettingsServices;
use Tests\Support\TestCase;

/**
 * SET-001 (wave 4): the persisted Marketplace.siteName actually
 * RENDERS — page titles, the storefront header brand and the footer
 * read the dynamic setting through the site_name() presentation
 * helper (the pre-wave-4 layouts read an env key that was never even
 * documented in env.example, so the persisted setting was write-only).
 *
 * @covers SET-001 (siteName enforcement — presentation)
 */
final class SiteNameRenderingTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Idempotent registrar (maintenance lane pattern).
        \Config\Services::registerModules();
    }

    protected function tearDown(): void
    {
        try {
            SettingsServices::settingsService()->update('siteName', 'FontMarket', 0, 'lane teardown');
        } catch (\Throwable $failure) {
            // The lane never depended on a persisted row in that case.
        }

        parent::tearDown();
    }

    public function testThePersistedSiteNameRendersInTitlesHeaderAndFooter(): void
    {
        SettingsServices::settingsService()->update('siteName', 'Wave Four Foundry', 1, 'SET-001 rendering lane');

        // Any public-layout page carries the brand; the 404 page is the
        // cheapest deterministic one.
        $page = $this->get('no-such-page');

        $body = (string) $page->response()->getBody();

        self::assertStringContainsString('Wave Four Foundry', $body, 'the storefront header renders the persisted site name');
        self::assertStringContainsString(
            '<title>Not found — Wave Four Foundry</title>',
            $body,
            'the page title suffix renders the persisted site name',
        );
        self::assertStringContainsString('©', $body, 'the footer carries the brand line');
    }
}
