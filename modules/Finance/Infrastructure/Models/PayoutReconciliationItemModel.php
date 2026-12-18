<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * payout_reconciliation_items CI4 model.
 *
 * @covers FIN-006
 */
final class PayoutReconciliationItemModel extends Model
{
    protected $table            = 'payout_reconciliation_items';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'payout_transaction_id',
        'expected_minor',
        'observed_minor',
        'currency',
        'source',
        'observed_ref',
        'status',
        'created_at',
    ];
}
