<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * finance_refund_allocations CI4 model (P1-RF-01 cumulative refund
 * allocation anchor — one row per order; updated only through
 * RefundAllocationRepositoryInterface::saveApplied()).
 *
 * @covers FIN-002 P1-RF-01
 */
final class RefundAllocationModel extends Model
{
    protected $table            = 'finance_refund_allocations';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'order_id',
        'currency',
        'captured_total_minor',
        'discount_minor',
        'cumulative_buyer_refund_minor',
        'cumulative_subsidy_reversal_minor',
        'cumulative_creator_reversal_minor',
        'allocation_version',
        'created_at',
        'updated_at',
    ];
}
