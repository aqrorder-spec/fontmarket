<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Stores;

use Modules\Settings\Application\Contracts\SettingStoreInterface;
use RuntimeException;

/**
 * Vendor-backed settings store: the ONLY place the codeigniter4/settings
 * package v2 public surface is touched, and ONLY behind the
 * function_exists('setting') guard (the package is in composer.json but has
 * no vendor tree in this authoring sandbox).
 *
 * NEEDS_REVIEW (ADR-0014): the guarded call surface below mirrors the
 * package's documented API (helper `setting()` with no args returns the
 * Settings service; `setting()->get('Context.key')` / `->set('Context.key',
 * $value)` with dot-contexts like 'Marketplace'). It must be verified
 * against the installed vendor at the owner install gate — the guard keeps
 * this sandbox/vendor-less runtime on the ArraySettingStore fallback.
 *
 * Values persist in the package's own `settings` table (vendor migration —
 * owner `spark migrate --all`, PLAN §3 note 16; this module owns no
 * settings migration).
 */
final class VendorSettingStore implements SettingStoreInterface
{
    public function __construct()
    {
        if (! function_exists('setting')) {
            throw new RuntimeException(
                'VendorSettingStore requires the codeigniter4/settings package '
                . '(global setting() helper) — absent in this sandbox. '
                . 'NEEDS_REVIEW ADR-0014: use the ArraySettingStore fallback or '
                . 'run `composer install` at the owner gate.'
            );
        }
    }

    public function has(string $key): bool
    {
        $this->assertVendorAvailable();

        // Null result means "unset" for our catalog (the only null default is
        // platformFeePercent = off, whose default is null anyway).
        return setting()->get($key) !== null;
    }

    public function get(string $key): mixed
    {
        $this->assertVendorAvailable();

        return setting()->get($key);
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertVendorAvailable();

        setting()->set($key, $value);
    }

    private function assertVendorAvailable(): void
    {
        if (! function_exists('setting')) {
            throw new RuntimeException(
                'codeigniter4/settings vendor helper became unavailable after construction '
                . '(NEEDS_REVIEW ADR-0014 vendor seam).'
            );
        }
    }
}
