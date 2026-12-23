<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * ledger_accounts CI4 model (table gateway only — state math lives in the
 * domain; repositories build explicit projections).
 *
 * @covers FIN-002
 */
final class LedgerAccountModel extends Model
{
    protected $table            = 'ledger_accounts';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'owner_type',
        'creator_id',
        'currency',
        'account_key',
        'created_at',
        'updated_at',
    ];
}
