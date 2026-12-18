<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * creator_statements CI4 model.
 *
 * @covers FIN-003
 */
final class CreatorStatementModel extends Model
{
    protected $table            = 'creator_statements';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'creator_id',
        'period_start',
        'period_end',
        'currency',
        'gross_minor',
        'fee_minor',
        'refund_minor',
        'adjustment_minor',
        'payable_minor',
        'generated_at',
        'created_at',
        'updated_at',
    ];
}
