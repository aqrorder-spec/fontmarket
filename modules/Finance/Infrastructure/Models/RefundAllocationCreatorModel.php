<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * finance_refund_allocation_creators CI4 model (P1-RF-01 per-creator
 * applied cumulative state — rewritten as a projection on every
 * saveApplied(); never updated row-by-row).
 *
 * @covers FIN-002 P1-RF-01
 */
final class RefundAllocationCreatorModel extends Model
{
    protected $table            = 'finance_refund_allocation_creators';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'allocation_id',
        'creator_id',
        'applied_reversal_minor',
        'created_at',
        'updated_at',
    ];
}
