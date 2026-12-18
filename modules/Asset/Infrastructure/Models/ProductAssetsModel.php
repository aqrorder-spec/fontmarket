<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Asset\Domain\Entities\ProductAsset;

/**
 * CI4 persistence model for product_assets (PRD §10.2; Asset module owns
 * the link table per PLAN.md §3 migration order step 6).
 *
 * useSoftDeletes = false: links pin exact versions (STR-007); history
 * stays queryable for moderation/audit surfaces.
 *
 * @covers STR-007
 */
final class ProductAssetsModel extends Model
{
    protected $table         = 'product_assets';
    protected $primaryKey    = 'id';
    protected $returnType     = ProductAsset::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat     = 'datetime';
    protected $createdField   = 'created_at';
    protected $updatedField   = 'updated_at';

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'product_id',
        'asset_id',
        'asset_version_id',
        'role',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'product_id'       => 'integer',
        'asset_id'         => 'integer',
        'asset_version_id' => 'integer',
    ];
}
