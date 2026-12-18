<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Catalog\Domain\Entities\ProductVersion;

/**
 * CI4 persistence model for product_versions (CAT-008). History rows are
 * immutable: useTimestamps=false (created_at is written explicitly by the
 * repository from the Clock), no updated_at, no soft deletes.
 *
 * @covers CAT-008
 */
final class ProductVersionsModel extends Model
{
    protected $table         = 'product_versions';
    protected $primaryKey    = 'id';
    protected $returnType    = ProductVersion::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /**
     * @var list<string>
     */
    protected $allowedFields = [
        'product_id',
        'version',
        'status',
        'snapshot',
        'change_summary',
        'reason',
        'changed_by',
        'created_at',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'product_id' => 'integer',
        'version'    => 'integer',
        'changed_by' => '?integer',
    ];
}
