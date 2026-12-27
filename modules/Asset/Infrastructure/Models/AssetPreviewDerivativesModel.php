<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Asset\Domain\Entities\AssetPreviewDerivative;

/**
 * CI4 persistence model for asset_preview_derivatives (S3-M06 /
 * AST-S3-09). Rows carry the parent linkage + the derived object
 * facts; useSoftDeletes = false — evidence rows persist.
 *
 * useTimestamps = false: the repository stamps created_at /
 * updated_at explicitly (the scan-results precedent).
 *
 * @covers S3-M06
 */
final class AssetPreviewDerivativesModel extends Model
{
    protected $table         = 'asset_preview_derivatives';
    protected $primaryKey    = 'id';
    protected $returnType     = AssetPreviewDerivative::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'asset_version_id',
        'kind',
        'status',
        'object_key',
        'checksum_sha256',
        'size_bytes',
        'content_type',
        'reason',
        'created_at',
        'updated_at',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'asset_version_id' => 'integer',
        'size_bytes'      => 'integer',
    ];
}
