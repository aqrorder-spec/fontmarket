<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Asset\Domain\Entities\AssetUploadSession;

/**
 * CI4 persistence model for asset_upload_sessions (PRD §10.2).
 *
 * useSoftDeletes = false: sessions are purgeable ONLY through the explicit
 * repository purgeExpired (STR-005 cleanup seam), never soft-hidden.
 *
 * @covers STR-002 STR-003 STR-005
 */
final class AssetUploadSessionsModel extends Model
{
    protected $table         = 'asset_upload_sessions';
    protected $primaryKey    = 'id';
    protected $returnType     = AssetUploadSession::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat     = 'datetime';
    protected $createdField   = 'created_at';
    protected $updatedField   = 'updated_at';

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id',
        'asset_id',
        'asset_class',
        'kind',
        'staging_key',
        'declared_size_bytes',
        'declared_checksum',
        'original_filename',
        'product_id',
        'status',
        'outcome_reason',
        'asset_version_id',
        'expires_at',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'declared_size_bytes' => '?integer',
        'product_id'      => '?integer',
        'asset_id'        => '?integer',
        'asset_version_id' => '?integer',
    ];
}
