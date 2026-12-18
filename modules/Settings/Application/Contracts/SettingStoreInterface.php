<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Contracts;

/**
 * Persistence port for runtime business settings (implemented by the
 * vendor-backed and array stores in Infrastructure/Stores).
 *
 * Keys are ALWAYS fully-qualified codeigniter4/settings keys namespaced
 * 'Marketplace.*' (e.g. 'Marketplace.siteName') — short keys never cross
 * this boundary. No own `settings` table exists: the vendor package ships
 * its own migration (owner `spark migrate --all`, PLAN §3 note 16).
 */
interface SettingStoreInterface
{
    /** Does the store hold a value for the qualified key? */
    public function has(string $key): bool;

    /** Raw stored value (normalized representation) or null when unset. */
    public function get(string $key): mixed;

    /** Persist the normalized value under the qualified key. */
    public function set(string $key, mixed $value): void;
}
