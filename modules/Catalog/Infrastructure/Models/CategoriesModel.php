<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Catalog\Domain\Entities\Category;

/**
 * CI4 persistence model for categories (CAT-003). Rows are never deleted —
 * deactivation is the is_active flag.
 *
 * @covers CAT-003
 */
final class CategoriesModel extends Model
{
    protected $table         = 'categories';
    protected $primaryKey    = 'id';
    protected $returnType    = Category::class;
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
        'slug',
        'name',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'is_active' => 'int-bool',
    ];
}
