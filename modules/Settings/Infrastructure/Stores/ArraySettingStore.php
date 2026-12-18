<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Stores;

use Modules\Settings\Application\Contracts\SettingStoreInterface;

/**
 * NON-PERSISTENT in-memory settings store: the sandbox/test fallback for
 * the authoring environment where the codeigniter4/settings vendor tree is
 * absent (interface-first seam; see VendorSettingStore for the real
 * persistence adapter). Values live only for the process lifetime — never
 * bind this in production; the module Config/Services resolves it only
 * when the `setting()` helper does not exist.
 */
final class ArraySettingStore implements SettingStoreInterface
{
    /** @var array<string, mixed> values by qualified key ('Marketplace.*') */
    private array $values = [];

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    /**
     * Raw stored snapshot — @internal test seam only (assert persisted
     * representations; e.g. platformFeePercent stored as '12.50').
     *
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->values;
    }
}
