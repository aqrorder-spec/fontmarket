<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;

/**
 * CI4 persistence model for product_license_options (CAT-006; License
 * part 2 table owned by Catalog). Current-configuration rows replaced
 * wholesale by SetProductPricing; no soft deletes.
 *
 * @covers CAT-006
 */
final class ProductLicenseOptionsModel extends Model
{
    protected $table         = 'product_license_options';
    protected $primaryKey    = 'id';
    protected $returnType    = ProductLicenseOption::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $protectFields = true;

    /**
     * @var list<string>
     */
    protected $allowedFields = [
        'product_id',
        'license_template_id',
        'price_override',
        'is_default',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'product_id'         => 'integer',
        'license_template_id' => 'integer',
        'price_override'     => '?integer',
        'is_default'         => 'int-bool',
        'is_active'          => 'int-bool',
    ];
}
