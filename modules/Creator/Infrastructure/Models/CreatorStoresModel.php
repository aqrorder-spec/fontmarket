<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Creator\Domain\Entities\CreatorStore;

/**
 * CI4 model for creator_stores (CRT-002).
 *
 * $allowedFields exhaustive; entity $returnType via CreatorStore::reconstruct();
 * soft deletes OFF (store rows are the only public identity, PRD §10.6).
 *
 * @covers CRT-002
 */
final class CreatorStoresModel extends Model
{
    protected $table            = 'creator_stores';
    protected $primaryKey       = 'id';
    protected $returnType       = CreatorStore::class;
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = true;
    protected $dateFormat        = 'datetime';
    protected $useAutoIncrement = true;

    protected $allowedFields = [
        'user_id',
        'slug',
        'display_name',
        'tagline',
        'bio',
    ];

    /**
     * @var array<string, string> entity hydration casts for find() paths
     */
    protected array $casts = [
        'id'      => 'int',
        'user_id' => 'int',
    ];
}
