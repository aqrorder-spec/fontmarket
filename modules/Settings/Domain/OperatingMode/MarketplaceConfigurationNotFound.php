<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

final class MarketplaceConfigurationNotFound extends \RuntimeException
{
    public static function forMarketplace(string $marketplaceKey): self
    {
        return new self(sprintf(
            '[marketplace] no active configuration for marketplace "%s".',
            $marketplaceKey,
        ));
    }
}
