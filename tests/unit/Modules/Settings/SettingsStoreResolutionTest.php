<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Settings;

use Modules\Settings\Config\Services as SettingsServices;
use Modules\Settings\Infrastructure\Stores\VendorSettingStore;
use Tests\Support\TestCase;

/**
 * PM7-REM-01 (PM-AUD-07 PM7-SET-06a): the guarded storage seam's
 * resolution pin. In any runtime where the vendor helper is loaded —
 * production, CLI, and THIS phpunit harness (app/Common/functions.php
 * is loaded through Autoload::$files, which require_once's the vendor
 * setting_helper) — the module registrar MUST resolve the PERSISTENT
 * vendor-backed store, never the non-persistent sandbox fallback.
 *
 * A silent future flip to ArraySettingStore would make every runtime
 * settings write non-persistent with zero visible failures elsewhere
 * — this lane exists to catch exactly that flip.
 *
 * @covers \Modules\Settings\Config\Services (the guarded seam resolution)
 */
final class SettingsStoreResolutionTest extends TestCase
{
    public function testTheSeamResolvesTheVendorStoreWhenTheHelperIsLoaded(): void
    {
        // The precondition: the vendor helper IS loaded in this runtime.
        self::assertTrue(
            function_exists('setting'),
            'the vendor setting() helper must be loaded in this runtime (Autoload::$files → app/Common/functions.php)',
        );

        self::assertInstanceOf(
            VendorSettingStore::class,
            SettingsServices::settingStore(),
            'with the vendor helper present the guarded seam must resolve the PERSISTENT vendor-backed store',
        );
    }
}
