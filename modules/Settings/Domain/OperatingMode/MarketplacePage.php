<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

/**
 * One code-defined seller-surface page (MOM-04, the SSOT §13 step:
 * "Register settings pages with required capabilities and permissions").
 * The registry lives in version-controlled code exactly like the
 * capability registry — the database never defines pages.
 *
 * @covers MOM-04
 */
final class MarketplacePage
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $href,
        public readonly string $capabilityKey,
        public readonly string $permission,
    ) {
    }
}
