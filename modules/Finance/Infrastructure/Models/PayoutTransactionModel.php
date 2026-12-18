<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * payout_transactions CI4 model.
 *
 * @covers FIN-005 FIN-006
 */
final class PayoutTransactionModel extends Model
{
    protected $table            = 'payout_transactions';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'payout_request_id',
        'provider_ref',
        'amount_minor',
        'currency',
        'status',
        'created_at',
        'updated_at',
    ];
}
