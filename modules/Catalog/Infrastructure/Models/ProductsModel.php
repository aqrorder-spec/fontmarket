<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Catalog\Domain\Entities\Product;

/**
 * CI4 persistence model for products (CAT-001..008).
 *
 * - $allowedFields exhaustive (mass-assignment guard, PRD §14.1 L3); id,
 *   creator_id and font_family_id are set only on insert (repository);
 *   timestamps are framework-managed.
 * - $returnType is the domain entity: CI4 4.7's DataConverter discovers
 *   Product::reconstruct() and rehydrates from casted rows; the repository
 *   also maps raw query-builder rows via Product::fromRow().
 * - useSoftDeletes = false: product history lives in product_versions and
 *   the status machine (archived), never in a deleted_at flag.
 *
 * @covers CAT-001 CAT-007 CAT-008
 */
final class ProductsModel extends Model
{
    protected $table         = 'products';
    protected $primaryKey    = 'id';
    protected $returnType    = Product::class;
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
        'creator_id',
        'font_family_id',
        'slug',
        'display_name',
        'short_description',
        'full_description',
        'design_story',
        'usage_notes',
        'price_amount_minor',
        'currency',
        'status',
        'version',
        'published_at',
        'archived_at',
    ];

    /**
     * Read-side casts; datetimes stay raw strings so the pure domain entity
     * can parse them itself.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'creator_id'        => 'integer',
        'font_family_id'    => 'integer',
        'price_amount_minor' => '?integer',
        'version'           => 'integer',
    ];
}
