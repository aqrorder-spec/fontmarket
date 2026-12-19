<?php

declare(strict_types=1);

namespace Modules\Checkout\Infrastructure\Repositories;

use CodeIgniter\Database\ConnectionInterface;
use Modules\Checkout\Domain\Contracts\CheckoutProductProjectionInterface;

/**
 * Read-model projection over the CATALOG and CREATOR module tables
 * (CHK-001/CHK-002/CHK-003) — the sanctioned MVP projection read mirroring
 * the Cart module's CartProductProjection precedent for the SAME
 * documented seam gap: the frozen Catalog read seams are slug-keyed
 * (PublishedProductQueryInterface::findPublishedBySlug) or option-scoped
 * (ProductPricingQueryInterface), while checkout snapshots carry the
 * STABLE product id — and confirm-time live revalidation needs the
 * product's CURRENT row facts (display name, published status, base
 * price, currency, creator identity) resolvable FROM that id.
 *
 * CREATOR-IDENTITY RESOLUTION PATH (chosen seam, documented): the frozen
 * Creator public profile seam is SLUG-keyed (CreatorPublicProfileQuery\
 * Interface::forSlug) and no by-user-id Application query exists; the
 * product row itself carries creator_id but not the store display name.
 * The cleanest existing seam is therefore this Checkout-side projection:
 * ONE bounded read joining products with creator_stores (store display
 * name by owner user id). Alternatives rejected: a slug-keyed full
 * ProductDetail build per line (heavy — the detail aggregate resolves
 * family/styles/metadata/taxonomy/options for a single row fact) and a
 * cross-module read of the Creator module's Domain repository contract
 * (breaks PRD §8.3's Query-Contract discipline).
 *
 * ⚠ CROSS-MODULE PROJECTION READ — READ-ONLY through the query builder;
 * it never writes to Catalog- or Creator-owned tables (PRD §8.3) and uses
 * NO foreign module Model class — only the shared database connection.
 *
 * ALL foreign table/column assumptions live in THIS file as constants —
 * the single reconciliation point with the owning modules' migrations
 * (RECONCILED 2026-12-18 against
 *   modules/Catalog/Database/Migrations/2026-12-18-020000_CreateCatalogTables.php:
 *     products(id, creator_id, slug, display_name, status,
 *              price_amount_minor, currency)
 *   modules/Creator/Database/Migrations/2026-12-18-010000_CreateCreatorTables.php:
 *     creator_stores(user_id [UNIQUE], display_name)):
 *
 * When the creator display name has no store row (the owner never opened
 * one), a deterministic fallback name is recorded — TBD (PRD-silent): the
 * snapshot needs a non-empty creator display name for order receipts and
 * payout attribution.
 *
 * Explicit projection — never SELECT * (PRD §27.2 rule 3). When Catalog
 * exposes an id-based public product query seam, only this implementation
 * changes (swap behind CheckoutProductProjectionInterface).
 *
 * @covers CHK-001 CHK-002 CHK-003
 */
final class CheckoutProductProjection implements CheckoutProductProjectionInterface
{
    // ----------------------------------------------------------------
    // Foreign table/column assumptions (single reconciliation point)
    // ----------------------------------------------------------------

    private const TABLE_PRODUCTS  = 'products';
    private const TABLE_STORES   = 'creator_stores';

    private const COL_ID          = 'id';
    private const COL_SLUG        = 'slug';
    private const COL_NAME       = 'display_name';
    private const COL_STATUS     = 'status';
    private const COL_PRICE_MINOR = 'price_amount_minor';
    private const COL_CURRENCY   = 'currency';
    private const COL_CREATOR_ID = 'creator_id';

    private const COL_STORE_USER  = 'user_id';
    private const COL_STORE_NAME = 'display_name';

    /** Explicit projection — never SELECT * (PRD §27.2 rule 3). */
    private const PROJECTION = 'products.id, products.slug, products.display_name, '
        . 'products.status, products.price_amount_minor, products.currency, '
        . 'products.creator_id, creator_stores.display_name AS creator_display_name';

    public function __construct(
        private readonly ConnectionInterface $connection,
    ) {
    }

    public function identityMap(array $productIds): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));

        if ($productIds === []) {
            return [];
        }

        $rows = $this->connection->table(self::TABLE_PRODUCTS)
            ->select(self::PROJECTION)
            ->join(
                self::TABLE_STORES,
                self::TABLE_STORES . '.' . self::COL_STORE_USER . ' = products.' . self::COL_CREATOR_ID,
                'left',
            )
            ->whereIn('products.' . self::COL_ID, $productIds)
            ->orderBy('products.' . self::COL_ID, 'ASC')
            ->get()
            ->getResultArray();

        $map = [];

        foreach ($rows as $row) {
            $creatorId = (int) $row[self::COL_CREATOR_ID];

            $map[(int) $row[self::COL_ID]] = [
                'slug'                => (string) $row[self::COL_SLUG],
                'display_name'        => (string) $row[self::COL_NAME],
                'status'              => (string) $row[self::COL_STATUS],
                'price_amount_minor'  => isset($row[self::COL_PRICE_MINOR]) && $row[self::COL_PRICE_MINOR] !== null
                    ? (int) $row[self::COL_PRICE_MINOR]
                    : null,
                'currency'            => isset($row[self::COL_CURRENCY]) && $row[self::COL_CURRENCY] !== null
                    ? (string) $row[self::COL_CURRENCY]
                    : null,
                'creator_id'          => $creatorId,
                'creator_display_name' => isset($row['creator_display_name']) && $row['creator_display_name'] !== null
                    ? (string) $row['creator_display_name']
                    : sprintf('Creator #%d', $creatorId),
            ];
        }

        return $map;
    }
}
