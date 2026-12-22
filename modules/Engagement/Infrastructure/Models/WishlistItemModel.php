<?php

declare(strict_types=1);

namespace Modules\Engagement\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Engagement\Domain\Entities\WishlistItem;

/**
 * CI4 persistence model for `wishlist_items` (PRD §6.11; ENG-005) —
 * insert/remove value rows; one pair per (wishlist, product) via the
 * UNIQUE constraint; reads hydrate the entity through the DataConverter
 * reconstruct() seam. No updated_at (append-only child,
 * coupon_redemptions pattern). The table carries NO product truth —
 * cards resolve live through the Catalog seam.
 *
 * @covers ENG-005
 */
final class WishlistItemModel extends Model
{
    protected $table         = 'wishlist_items';
    protected $primaryKey    = 'id';
    protected $returnType    = WishlistItem::class;
    protected $useSoftDeletes = false;

    /** @var list<string> */
    protected $allowedFields = [
        'wishlist_id',
        'product_id',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $updatedField  = '';  // append-only: created_at only

    /**
     * Read-side casts (DataConverter gate — CouponModel note applies).
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'wishlist_id' => 'integer',
        'product_id'  => 'integer',
    ];
}
