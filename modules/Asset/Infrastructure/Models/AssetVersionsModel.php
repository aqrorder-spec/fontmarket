<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Asset\Domain\Entities\AssetVersion;

/**
 * CI4 persistence model for asset_versions (PRD §10.2; STR-007).
 *
 * useSoftDeletes = false — version history is append-only and immutable
 * once ready; rows are NEVER removed (past transactions keep referencing
 * their keys).
 *
 * @covers STR-002 STR-007
 */
final class AssetVersionsModel extends Model
{
    protected $table         = 'asset_versions';
    protected $primaryKey    = 'id';
    protected $returnType     = AssetVersion::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat     = 'datetime';
    protected $createdField   = 'created_at';
    protected $updatedField   = 'updated_at';

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'asset_id',
        'version_no',
        'object_key',
        'status',
        'checksum_sha256',
        'size_bytes',
        'content_type',
        'storage_bucket',
        'encryption',
        'uploaded_by',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'version_no' => 'integer',
        'size_bytes' => '?integer',
        'uploaded_by' => 'integer',
    ];
}
