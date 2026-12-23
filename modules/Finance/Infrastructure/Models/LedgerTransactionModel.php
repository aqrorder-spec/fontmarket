<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * ledger_transactions CI4 model (append-only — repositories never call
 * update()/delete() through it).
 *
 * @covers FIN-001 FIN-002
 */
final class LedgerTransactionModel extends Model
{
    protected $table            = 'ledger_transactions';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'txn_ref',
        'order_id',
        'refund_ref',
        'payout_ref',
        'kind',
        'currency',
        'source_key',
        'commission_config_snapshot',
        'created_at',
    ];
}
