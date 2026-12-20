<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * CI4 persistence model for the ordered collection->product map
 * (CAT-009). Written exclusively through CollectionRepository (attach/
 * detach inside the command's transaction) — the model exists for the
 * map-row lifecycle and timestamps only.
 *
 * @covers CAT-009
 */
final class CollectionProductsModel extends Model
{
    protected $table         = 'collection_products';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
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
        'collection_id',
        'product_id',
        'sort_order',
    ];
}
