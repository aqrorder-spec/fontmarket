<?php

declare(strict_types=1);

namespace Tests\Support\Engagement;

use Tests\Support\Catalog\CatalogTestDatabase;

/**
 * Shared-schema staging for the Engagement feature lane (ADR-0026):
 * users, published products and REAL entitlement rows with their full
 * FK-honest parent chain (family/product/license option → orders →
 * order_items → license_snapshots → entitlements — the same chain
 * Tests\Support\Delivery\DeliveryTestDatabase::ensureEntitlement
 * stages, adapted to a caller-chosen PRODUCT id so review eligibility
 * is product-scoped).
 *
 * All inserts are idempotent and FK-safe on the shared SQLite file
 * (PRAGMA foreign_keys = ON); rows are cleaned by the feature tests'
 * Table::truncateMaster() tearDown.
 */
final class EngagementTestDatabase
{
    /**
     * Raw Shield users row (FK anchor + reviewer-label join partner);
     * idempotent on the user id.
     */
    public static function user(int $id): int
    {
        $existing = db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return $id;
        }

        db()->table('users')->insert([
            'id'       => $id,
            'username' => sprintf('eng-user-%d', $id),
            'email'    => sprintf('eng-user-%d@example.test', $id),
        ]);

        return $id;
    }

    /**
     * Published product (review/wishlist target); idempotent on the slug.
     * Each product gets its OWN family (products.font_family_id is UNIQUE
     * — one product per family on this marketplace), keyed by the slug so
     * repeated staging of the same slug stays idempotent.
     */
    public static function publishedProduct(string $slug, int $creatorId = 3): int
    {
        $familyId = CatalogTestDatabase::family('Engagement Family ' . $slug);

        return CatalogTestDatabase::product($creatorId, $familyId, $slug, 'published');
    }

    /**
     * A REAL ACTIVE entitlement for (buyer, product) with the full FK
     * parent chain — the exact seam the License EntitlementQuery reads
     * (ADR-0026 §2). Returns the entitlement id.
     */
    public static function activeEntitlement(int $buyerId, int $productId): int
    {
        $existing = db()->table('entitlements')
            ->select('id')
            ->where('buyer_id', $buyerId)
            ->where('product_id', $productId)
            ->limit(1)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        self::user($buyerId);
        self::user(3); // fixture creator (order_items.creator_id FK)

        $templateId = CatalogTestDatabase::licenseTemplate(1);
        $optionId   = CatalogTestDatabase::licenseOption($productId, $templateId);
        $slug       = (string) db()->table('products')->select('slug')->where('id', $productId)->limit(1)->get()->getRowArray()['slug'];
        $suffix     = $buyerId . '-' . $productId;

        db()->table('orders')->insert([
            'order_number'    => 'FM-ENG-' . $suffix,
            'buyer_id'        => $buyerId,
            'status'          => 'fulfilled',
            'currency'        => 'USD',
            'subtotal_minor'  => 4900,
            'discount_minor'  => 0,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'     => 4900,
            'idempotency_key' => 'eng-ent-' . $suffix,
            'placed_at'       => '2026-12-23 10:00:00',
            'paid_at'         => '2026-12-23 10:00:00',
            'created_at'      => '2026-12-23 10:00:00',
            'updated_at'      => '2026-12-23 10:00:00',
        ]);

        $orderId = (int) db()->insertID();

        db()->table('order_items')->insert([
            'order_id'           => $orderId,
            'product_id'         => $productId,
            'product_slug'       => $slug,
            'product_display_name' => 'Engagement Fixture Product',
            'creator_id'         => 3,
            'creator_display_name' => 'Engagement Fixture Creator',
            'license_option_id'  => $optionId,
            'license_snapshot'   => json_encode([
                'template_id'      => $templateId,
                'name'             => 'Desktop Commercial',
                'description'      => 'Fixture license terms.',
                'template_version' => 'v1',
                'usage_limits'     => [['kind' => 'desktop', 'limit' => 5]],
            ]),
            'asset_version_id'   => null,
            'unit_price_minor'   => 4900,
            'discount_minor'     => 0,
            'fee_minor'          => 0,
            'total_minor'        => 4900,
            'quantity'           => 1,
            'created_at'         => '2026-12-23 10:00:00',
        ]);

        $orderItemId = (int) db()->insertID();

        db()->table('license_snapshots')->insert([
            'order_item_id'       => $orderItemId,
            'license_option_id'   => $optionId,
            'license_template_id' => $templateId,
            'terms_snapshot'      => json_encode([
                'template_id'      => $templateId,
                'name'             => 'Desktop Commercial',
                'description'      => 'Fixture license terms.',
                'template_version' => 'v1',
                'usage_limits'     => [['kind' => 'desktop', 'limit' => 5]],
            ]),
            'currency'            => 'USD',
            'price_minor'         => 4900,
            'template_version'    => 'v1',
            'created_at'          => '2026-12-23 10:00:00',
        ]);

        $snapshotId = (int) db()->insertID();

        db()->table('entitlements')->insert([
            'buyer_id'            => $buyerId,
            'order_id'            => $orderId,
            'order_item_id'       => $orderItemId,
            'product_id'          => $productId,
            'asset_version_id'    => null,
            'license_snapshot_id' => $snapshotId,
            'status'              => 'active',
            'created_at'          => '2026-12-23 10:00:00',
            'updated_at'          => '2026-12-23 10:00:00',
        ]);

        return (int) db()->insertID();
    }

    /**
     * Stage a review row; returns the review id. Stages the buyer user row
     * (reviews.buyer_id FK anchor).
     *
     * @param array<string, mixed> $overrides
     */
    public static function review(int $productId, int $buyerId, int $rating, string $status, array $overrides = []): int
    {
        self::user($buyerId);

        db()->table('reviews')->insert(array_merge([
            'product_id' => $productId,
            'buyer_id'   => $buyerId,
            'rating'     => $rating,
            'title'      => null,
            'body'       => 'Fixture review body long enough for the minimum.',
            'status'     => $status,
            'created_at' => '2026-12-23 10:00:00',
            'updated_at' => '2026-12-23 10:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Stage a wishlist row; returns the wishlist id.
     *
     * @param array<string, mixed> $overrides
     */
    public static function wishlist(int $ownerId, string $name, array $overrides = []): int
    {
        db()->table('wishlists')->insert(array_merge([
            'owner_id'   => $ownerId,
            'name'       => $name,
            'visibility' => 'private',
            'created_at' => '2026-12-23 10:00:00',
            'updated_at' => '2026-12-23 10:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Stage a wishlist item row.
     */
    public static function wishlistItem(int $wishlistId, int $productId): void
    {
        db()->table('wishlist_items')->insert([
            'wishlist_id' => $wishlistId,
            'product_id'  => $productId,
            'created_at'  => '2026-12-23 10:00:00',
        ]);
    }

    /**
     * Stage a review report row; returns the report id. Stages the
     * reporter AND the review's buyer user rows (both are FK anchors of
     * review_reports).
     *
     * @param array<string, mixed> $overrides
     */
    public static function report(int $reviewId, int $reporterId, array $overrides = []): int
    {
        self::user($reporterId);

        $review = db()->table('reviews')->select('buyer_id')->where('id', $reviewId)->limit(1)->get()->getRowArray();

        if ($review !== null) {
            self::user((int) $review['buyer_id']);
        }

        db()->table('review_reports')->insert(array_merge([
            'review_id'   => $reviewId,
            'reporter_id' => $reporterId,
            'reason'      => 'Fixture report reason',
            'details'     => null,
            'status'      => 'open',
            'created_at'  => '2026-12-23 10:00:00',
            'updated_at'  => '2026-12-23 10:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }
}
