<?php

declare(strict_types=1);

namespace Tests\Unit\Common;

use Tests\Support\TestCase;

/**
 * WO Phase 5 finding F-19 (ADR-0003 "Vite manifest bridge"): the views call
 * asset('resources/css/app.css'); the Vite manifest is keyed WITHOUT the
 * resources/ root ('css/app.css'). The lookup missed, the fallback doubled
 * the prefix (/resources/resources/css/app.css -> 404) and every built
 * deployment rendered unstyled pages with dead JavaScript.
 *
 * @covers ADR-0003
 */
final class AssetHelperTest extends TestCase
{
    public function testAnEntryMissingFromTheManifestFallsBackToItsResourcesPath(): void
    {
        $this->assertSame('/resources/css/not-built.css', asset('resources/css/not-built.css'));
    }

    public function testABuiltEntryResolvesToItsHashedBuildFile(): void
    {
        $manifest = config('App')->viteManifest ?? ROOTPATH . 'public/build/.vite/manifest.json';

        if (! is_file($manifest)) {
            $this->markTestSkipped('The Vite manifest is built by `npm run build` (CI builds it after the test step).');
        }

        $url = asset('resources/css/app.css');

        $this->assertMatchesRegularExpression('@^/build/assets/styles-[A-Za-z0-9_-]+\.css$@', $url);
        $this->assertFileExists(ROOTPATH . 'public' . $url);
    }
}
