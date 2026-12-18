<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * ledger_entries CI4 model (append-only, invariant 9 — no updated_at
 * column at all; repositories never update/delete).
 *
 * @covers FIN-002
 */
final class LedgerEntryModel extends Model
{
    protected $table            = 'ledger_entries';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'ledger_transaction_id',
        'ledger_account_id',
        'direction',
        'category',
        'amount_minor',
        'currency',
        'created_at',
    ];
}
