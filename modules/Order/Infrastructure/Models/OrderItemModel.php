<?php

declare(strict_types=1);

namespace Modules\Order\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Order\Domain\Entities\OrderItem;

/**
 * CI4 persistence model for order_items (CHK-003/LIC-002). Snapshot rows
 * are INSERT-ONLY: useTimestamps=false (created_at is written explicitly
 * by the repository from the Clock inside the caller's transaction), no
 * updated_at, no soft deletes — the frozen snapshot never changes after
 * insert.
 *
 * @covers PAY-001 CHK-003
 */
final class OrderItemModel extends Model
{
    protected $table         = 'order_items';
    protected $primaryKey    = 'id';
    protected $returnType    = OrderItem::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /**
     * @var list<string>
     */
    protected $allowedFields = [
        'order_id',
        'product_id',
        'product_slug',
        'product_display_name',
        'creator_id',
        'creator_display_name',
        'license_option_id',
        'license_snapshot',
        'asset_version_id',
        'unit_price_minor',
        'discount_minor',
        'fee_minor',
        'total_minor',
        'quantity',
        'created_at',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'order_id'        => 'integer',
        'product_id'      => 'integer',
        'creator_id'      => 'integer',
        'license_option_id' => 'integer',
        'asset_version_id' => '?integer',
        'unit_price_minor' => 'integer',
        'discount_minor'  => 'integer',
        'fee_minor'       => 'integer',
        'total_minor'     => 'integer',
        'quantity'        => 'integer',
    ];
}
