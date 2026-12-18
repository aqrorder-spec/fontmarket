<?php

declare(strict_types=1);

namespace Modules\Order\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Order\Domain\Entities\OrderStatusHistory;

/**
 * CI4 persistence model for order_status_histories (invariant 12).
 * History rows are append-only: useTimestamps=false (created_at is
 * written explicitly by the repository from the Clock), no updated_at,
 * no soft deletes.
 *
 * @covers PAY-001 CHK-003
 */
final class OrderStatusHistoryModel extends Model
{
    protected $table         = 'order_status_histories';
    protected $primaryKey    = 'id';
    protected $returnType    = OrderStatusHistory::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /**
     * @var list<string>
     */
    protected $allowedFields = [
        'order_id',
        'from_status',
        'to_status',
        'actor_id',
        'reason',
        'provider_reference',
        'created_at',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'order_id' => 'integer',
        'actor_id' => '?integer',
    ];
}
