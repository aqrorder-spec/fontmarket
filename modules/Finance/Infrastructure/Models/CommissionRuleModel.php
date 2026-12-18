<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * commission_rules CI4 model (config rows — mutable, version-bumped; ships
 * EMPTY per DEC-010).
 *
 * @covers FIN-001
 */
final class CommissionRuleModel extends Model
{
    protected $table            = 'commission_rules';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields    = [
        'name',
        'rate_basis_points',
        'currency',
        'is_active',
        'version',
        'created_at',
        'updated_at',
    ];
}
