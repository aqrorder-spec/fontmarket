<?php

declare(strict_types=1);

namespace Modules\Cart\Infrastructure\Repositories;

use CodeIgniter\Database\ConnectionInterface;
use Modules\Cart\Domain\Contracts\CartProductProjectionInterface;

/**
 * Read-model projection over the CATALOG module's products table (CHK-001/
 * CHK-002) — the sanctioned MVP projection read mirroring the Search module
 * precedent (its PublishedProductProjection) for a documented seam gap: the
 * frozen Catalog read seams are slug-keyed or option-scoped and do not
 * resolve a product's identity fields FROM an id, which the cart read path
 * needs (cart_items stores the stable product id, never the mutable slug).
 *
 * ⚠ CROSS-MODULE PROJECTION READ — READ-ONLY through the query builder; it
 * never writes to Catalog-owned tables (PRD §8.3) and uses NO Catalog Model
 * class — only the shared database connection.
 *
 * ALL Catalog table/column assumptions live in THIS file as constants — the
 * single reconciliation point with the Catalog module's migrations
 * (RECONCILED 2026-12-18 against 2026-12-18-020000_CreateCatalogTables.php):
 *   products(id, slug, display_name, status, price_amount_minor, currency)
 *
 * Explicit projection — never SELECT * (PRD §27.2 rule 3). When Catalog
 * exposes an id-based public product query seam, only this implementation
 * changes (swap behind CartProductProjectionInterface).
 *
 * @covers CHK-001 CHK-002
 */
final class CartProductProjection implements CartProductProjectionInterface
{
    // ----------------------------------------------------------------
    // Catalog table/column assumptions (single reconciliation point)
    // ----------------------------------------------------------------

    private const TABLE_PRODUCTS = 'products';

    private const COL_ID          = 'id';
    private const COL_SLUG        = 'slug';
    private const COL_NAME        = 'display_name';
    private const COL_STATUS      = 'status';
    private const COL_PRICE_MINOR = 'price_amount_minor';
    private const COL_CURRENCY    = 'currency';

    /** Explicit projection — never SELECT * (PRD §27.2 rule 3). */
    private const PROJECTION = 'id, slug, display_name, status, price_amount_minor, currency';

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
            ->whereIn(self::COL_ID, $productIds)
            ->orderBy(self::COL_ID, 'ASC')
            ->get()
            ->getResultArray();

        $map = [];

        foreach ($rows as $row) {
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
            ];
        }

        return $map;
    }
}
