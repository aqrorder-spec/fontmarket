<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Catalog\Domain\Entities\Collection;

/**
 * CI4 persistence model for collections (CAT-009).
 *
 * - $allowedFields exhaustive (mass-assignment guard, PRD §14.1 L3); id
 *   is set only on insert (repository).
 * - useTimestamps = true: created_at/updated_at framework-managed.
 * - useSoftDeletes = false: curation rows are physically deleted (the
 *   map rows cascade in the repository within the same transaction).
 *
 * @covers CAT-009
 */
final class CollectionsModel extends Model
{
    protected $table         = 'collections';
    protected $primaryKey    = 'id';
    protected $returnType    = Collection::class;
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
        'title',
        'description',
        'is_visible',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'is_visible' => 'int-bool',
    ];
}
