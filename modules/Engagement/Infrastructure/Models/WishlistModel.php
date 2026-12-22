<?php

declare(strict_types=1);

namespace Modules\Engagement\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Engagement\Domain\Entities\Wishlist;

/**
 * CI4 persistence model for `wishlists` (PRD §6.11; ENG-004). Reads
 * hydrate the entity through the DataConverter reconstruct() seam.
 * Visibility is a plain discriminator validated in the domain
 * (status-as-VARCHAR house rule).
 *
 * @covers ENG-004
 */
final class WishlistModel extends Model
{
    protected $table         = 'wishlists';
    protected $primaryKey    = 'id';
    protected $returnType    = Wishlist::class;
    protected $useSoftDeletes = false;

    /** @var list<string> */
    protected $allowedFields = [
        'owner_id',
        'name',
        'visibility',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';

    /**
     * Read-side casts (DataConverter gate — CouponModel note applies).
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'owner_id' => 'integer',
    ];
}
