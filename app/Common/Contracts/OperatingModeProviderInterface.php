<?php

declare(strict_types=1);

namespace Common\Contracts;

use Common\Marketplace\OperatingMode;

/**
 * The active marketplace operating-mode provider (the SSOT §7.1).
 */
interface OperatingModeProviderInterface
{
    public function current(string $marketplaceKey): OperatingMode;

    public function currentVersion(string $marketplaceKey): int;
}
