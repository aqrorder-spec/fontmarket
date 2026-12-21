<?php

declare(strict_types=1);

namespace Modules\Order\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Order\Domain\Entities\Order;

/**
 * CI4 persistence model for orders (PAY-001).
 *
 * - $allowedFields EXACT column list (mass-assignment guard); money and
 *   identity fields exist for INSERT only — the sole post-insert update
 *   path is DatabaseOrderRepository::updateStatus(), which writes exactly
 *   status (+ paid_at on markPaid). CHK-003 immutability is enforced at
 *   the repository/use-case layer, not by the schema alone.
 * - $returnType is the domain entity: CI4 4.7's DataConverter discovers
 *   Order::reconstruct() and rehydrates from casted rows.
 * - useSoftDeletes = false: order history lives in
 *   order_status_histories and the status machine (terminal states), never
 *   in a deleted_at flag (financial records are never soft-deleted).
 * - useTimestamps = true: created_at/updated_at are framework-managed;
 *   placed_at is set explicitly by PlaceOrder (alias of created_at at
 *   placement).
 *
 * @covers PAY-001 CHK-003
 */
final class OrderModel extends Model
{
    protected $table         = 'orders';
    protected $primaryKey   = 'id';
    protected $returnType   = Order::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $protectFields = true;

    /**
     * @var list<string>
     */
    protected $allowedFields = [
        'order_number',
        'buyer_id',
        'status',
        'currency',
        'subtotal_minor',
        'discount_minor',
        'fee_minor',
        'tax_minor',
        'total_minor',
        'idempotency_key',
        'commission_config_snapshot',
        'coupon_snapshot',
        'placed_at',
        'paid_at',
    ];

    /**
     * Read-side casts; datetimes stay raw strings so the pure domain entity
     * can parse them itself.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'buyer_id'       => 'integer',
        'subtotal_minor' => 'integer',
        'discount_minor' => 'integer',
        'fee_minor'      => 'integer',
        'tax_minor'      => 'integer',
        'total_minor'    => 'integer',
    ];
}
