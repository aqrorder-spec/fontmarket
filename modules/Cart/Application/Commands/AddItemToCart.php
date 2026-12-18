<?php

declare(strict_types=1);

namespace Modules\Cart\Application\Commands;

use Common\Authorization\Authorizer;
use Modules\Cart\Config\CartRules;
use Modules\Cart\Domain\Contracts\CartItemRepositoryInterface;
use Modules\Cart\Domain\Contracts\CartRepositoryInterface;
use Modules\Cart\Domain\Exceptions\CurrencyMismatch;
use Modules\Cart\Domain\Exceptions\ProductNotPurchasable;
use Modules\Cart\Domain\Exceptions\QuantityOutOfRange;
use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Catalog\Application\Contracts\PublishedProductQueryInterface;
use Modules\Analytics\Config\Services as AnalyticsServices;

/**
 * Add a purchasable catalog item to the user's cart (CHK-001; PRD §6.5).
 *
 * Purchasability is validated SERVER-SIDE against the live catalog at
 * mutation time: the product must resolve as published through the frozen
 * Catalog seam (PublishedProductQueryInterface::findPublishedBySlug) and
 * the license option must be active and scoped to that product
 * (ProductPricingQueryInterface::findActiveOption). The browser may only
 * send identifiers + quantity — never a price (CHK-002: no price is stored
 * anyway; the schema has no price columns).
 *
 * Cart semantics:
 *   - the cart is created lazily on the first add (one cart per user);
 *   - carts.currency is resolved from the first item and the cart stays
 *     single-currency (a differing item currency trips CurrencyMismatch;
 *     the mixed-currency policy itself is TBD — DEC-008);
 *   - re-adding the same (product, license option) merges quantities,
 *     saturating at CartRules::QUANTITY_MAX (upsert).
 *
 * Authorization: ownership (IDOR) — the actor must BE the cart user; there
 * is intentionally no cart-specific permission (Permissions has none; the
 * checkout gate CHECKOUT_EXECUTE belongs to the future Checkout module).
 *
 * No outbox events are emitted (PRD §6.5 lists none for the cart — the
 * checkout seam owns order-scoped events) and no audit row is written for
 * routine cart edits. The `cart.item_added` analytics note (PRD §6.12)
 * is recorded best-effort through the wave-6 Analytics seam — a failure
 * never surfaces to the buyer.
 *
 * @covers CHK-001 CHK-002 CHK-003
 */
final class AddItemToCart
{
    public function __construct(
        private readonly CartRepositoryInterface $carts,
        private readonly CartItemRepositoryInterface $items,
        private readonly PublishedProductQueryInterface $publishedProducts,
        private readonly ProductPricingQueryInterface $pricing,
        private readonly Authorizer $authorizer,
    ) {
    }

    /**
     * @return int the affected cart item id
     *
     * @throws \Common\Authorization\AuthorizationDeniedException actor is not the cart user
     * @throws ProductNotPurchasable  product unpublished/unknown, option absent/inactive, or unpriced
     * @throws QuantityOutOfRange     quantity outside CartRules bounds
     * @throws CurrencyMismatch       item currency differs from the resolved cart currency
     */
    public function handle(int $userId, string $productSlug, int $licenseOptionId, int $quantity): int
    {
        $this->authorizer->requireOwnership($userId);

        if ($quantity < CartRules::QUANTITY_MIN || $quantity > CartRules::QUANTITY_MAX) {
            throw QuantityOutOfRange::forValue($quantity, CartRules::QUANTITY_MIN, CartRules::QUANTITY_MAX);
        }

        $detail = $this->publishedProducts->findPublishedBySlug($productSlug);

        if ($detail === null) {
            throw ProductNotPurchasable::forSlug($productSlug);
        }

        $productId = (int) ($detail->product['id'] ?? 0);

        if ($productId <= 0) {
            // Defensive: a detail row without a resolvable id is not purchasable.
            throw ProductNotPurchasable::forSlug($productSlug);
        }

        $option = $this->pricing->findActiveOption($productId, $licenseOptionId);

        if ($option === null) {
            // Absent, inactive, or scoped to a different product — all identical
            // to the buyer: not purchasable (no option-existence oracle).
            throw ProductNotPurchasable::forOption($productId, $licenseOptionId);
        }

        $itemCurrency = $option->productCurrency
            ?? (isset($detail->product['currency']) && $detail->product['currency'] !== null
                ? (string) $detail->product['currency']
                : null);

        if ($itemCurrency === null) {
            // No currency-resolvable price on this configuration — refuse the add
            // instead of storing an unpriceable line.
            throw ProductNotPurchasable::unpriced($productId, $licenseOptionId);
        }

        $cart = $this->carts->findOrCreateForUser($userId, $itemCurrency);

        if ($cart->currency !== null && $cart->currency !== $itemCurrency) {
            throw CurrencyMismatch::between($cart->currency, $itemCurrency);
        }

        $itemId = $this->items->upsertQuantity(
            (int) ($cart->id ?? 0),
            $productId,
            $licenseOptionId,
            $quantity,
            CartRules::QUANTITY_MAX,
        );

        // Wave-6 sanctioned analytics seam (PRD §6.12 `cart.item_added`):
        // best-effort note AFTER the write — never affects the mutation's
        // result; failures are logged and swallowed.
        try {
            AnalyticsServices::analyticsRecorder()->record('cart.item_added', $userId, [
                'product_id'        => $productId,
                'license_option_id' => $licenseOptionId,
                'quantity'          => $quantity,
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[analytics] record failed: ' . $e->getMessage());
        }

        return $itemId;
    }
}
