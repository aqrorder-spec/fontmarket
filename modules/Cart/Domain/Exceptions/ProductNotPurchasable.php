<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Exceptions;

use RuntimeException;

/**
 * Add-to-cart refused because the product/option is not purchasable RIGHT
 * NOW: unknown or unpublished product slug, absent or deactivated license
 * option, or an unpriced configuration (no currency-resolvable price).
 *
 * CHK-001 spirit: purchasability is always validated server-side against
 * the live catalog state at mutation time — never against anything the
 * browser sent (the browser may only send identifiers + quantity).
 *
 * @covers CHK-001
 */
final class ProductNotPurchasable extends RuntimeException
{
    public static function forSlug(string $slug): self
    {
        return new self(sprintf('Product "%s" is not available for purchase.', $slug));
    }

    public static function forOption(int $productId, int $optionId): self
    {
        return new self(sprintf(
            'License option #%d is not available for product #%d.',
            $optionId,
            $productId,
        ));
    }

    public static function unpriced(int $productId, int $optionId): self
    {
        return new self(sprintf(
            'Product #%d with license option #%d has no price configured yet.',
            $productId,
            $optionId,
        ));
    }
}
