<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * payout_requests CI4 model.
 *
 * @covers FIN-004 FIN-005
 */
final class PayoutRequestModel extends Model
{
    protected $table            = 'payout_requests';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'payout_ref',
        'creator_id',
        'amount_minor',
        'currency',
        'status',
        'requested_by',
        'approved_by',
        'reason',
        'provider_ref',
        'created_at',
        'updated_at',
        'processed_at',
    ];
}
