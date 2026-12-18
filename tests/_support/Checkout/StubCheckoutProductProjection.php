<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Checkout\Domain\Contracts\CheckoutProductProjectionInterface;

/**
 * Test double for the Checkout product identity projection (module-local
 * seam over the Catalog/Creator tables): a scripted identity map plus a
 * row builder — ConfirmCheckout live-revalidation tests never touch the
 * database.
 */
final class StubCheckoutProductProjection implements CheckoutProductProjectionInterface
{
    /** @param array<int, array<string, mixed>> $identityMap product id => identity row */
    public function __construct(private readonly array $identityMap)
    {
    }

    public function identityMap(array $productIds): array
    {
        $map = [];

        foreach ($productIds as $productId) {
            if (isset($this->identityMap[(int) $productId])) {
                $map[(int) $productId] = $this->identityMap[(int) $productId];
            }
        }

        return $map;
    }

    /**
     * Convenience fixture builder for one live identity row.
     *
     * @param array{slug?: string, displayName?: string, status?: string, basePrice?: ?int, currency?: ?string, creatorId?: int, creatorDisplayName?: string} $definition
     *
     * @return array<string, mixed>
     */
    public static function row(array $definition = []): array
    {
        return [
            'slug'                => $definition['slug'] ?? 'first-font',
            'display_name'        => $definition['displayName'] ?? 'First Font',
            'status'              => $definition['status'] ?? 'published',
            'price_amount_minor'  => array_key_exists('basePrice', $definition) ? $definition['basePrice'] : 2500,
            'currency'            => array_key_exists('currency', $definition) ? $definition['currency'] : 'USD',
            'creator_id'          => $definition['creatorId'] ?? 9,
            'creator_display_name' => $definition['creatorDisplayName'] ?? 'First Foundry',
        ];
    }
}
