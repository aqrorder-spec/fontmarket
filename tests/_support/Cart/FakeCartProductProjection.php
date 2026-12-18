<?php

declare(strict_types=1);

namespace Tests\Support\Cart;

use Modules\Cart\Domain\Contracts\CartProductProjectionInterface;

/**
 * Test double for the module-internal CartProductProjectionInterface seam:
 * an in-memory product identity map (the shape produced by the real
 * projection — slug/display_name/status/base price/currency keyed by id).
 */
final class FakeCartProductProjection implements CartProductProjectionInterface
{
    /**
     * @param array<int, array{slug: string, display_name: string, status: string, price_amount_minor: ?int, currency: ?string}> $rows
     */
    public function __construct(private readonly array $rows = [])
    {
    }

    /**
     * Convenience fixture builder.
     *
     * @param array{slug?: string, display_name?: string, status?: string, price_amount_minor?: ?int, currency?: ?string} $definition
     *
     * @return array{slug: string, display_name: string, status: string, price_amount_minor: ?int, currency: ?string}
     */
    public static function row(array $definition = []): array
    {
        return [
            'slug'               => (string) ($definition['slug'] ?? 'font-a'),
            'display_name'      => (string) ($definition['display_name'] ?? 'Font A'),
            'status'             => (string) ($definition['status'] ?? 'published'),
            'price_amount_minor' => array_key_exists('price_amount_minor', $definition)
                ? $definition['price_amount_minor']
                : 4900,
            'currency'          => array_key_exists('currency', $definition)
                ? $definition['currency']
                : 'USD',
        ];
    }

    public function identityMap(array $productIds): array
    {
        $map = [];

        foreach ($productIds as $productId) {
            if (array_key_exists($productId, $this->rows)) {
                $map[(int) $productId] = $this->rows[(int) $productId];
            }
        }

        return $map;
    }
}
