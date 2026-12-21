<?php

declare(strict_types=1);

namespace Modules\Promotion\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Promotion\Domain\Entities\CouponRedemption;

/**
 * CI4 persistence model for `coupon_redemptions` (PRD §6.10; MKT-002) —
 * insert-only usage ledger; reads hydrate the entity through the
 * DataConverter reconstruct() seam. No updated_at (append-only child,
 * insert-only discipline: order_items/order_status_histories pattern).
 *
 * @covers MKT-002 MKT-004
 */
final class CouponRedemptionModel extends Model
{
    protected $table         = 'coupon_redemptions';
    protected $primaryKey    = 'id';
    protected $returnType    = CouponRedemption::class;
    protected $useSoftDeletes = false;

    /** @var list<string> */
    protected $allowedFields = [
        'coupon_id',
        'order_id',
        'buyer_id',
        'code_snapshot',
        'discount_minor',
        'coupon_snapshot',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $updatedField  = '';  // append-only: created_at only

    /**
     * Read-side casts (DataConverter gate — the reconstruct() seam only
     * engages when casts are declared; CouponModel note applies).
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'coupon_id' => 'integer',
        'order_id' => 'integer',
        'buyer_id' => 'integer',
        'discount_minor' => 'integer',
    ];
}
