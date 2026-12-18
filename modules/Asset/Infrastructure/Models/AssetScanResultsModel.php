<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Asset\Domain\Entities\AssetScanResult;

/**
 * CI4 persistence model for asset_scan_results (PRD §10.2).
 *
 * Rows are write-only evidence of inspection outcomes (STR-006): every
 * scanning stage appends one row; nothing updates or deletes them here.
 * useSoftDeletes = false — evidence must persist.
 *
 * useTimestamps = false: the table carries scanned_at + created_at only
 * (no updated_at); the repository stamps created_at explicitly so no
 * framework auto-timestamp edge case applies to evidence rows.
 *
 * @covers STR-006
 */
final class AssetScanResultsModel extends Model
{
    protected $table         = 'asset_scan_results';
    protected $primaryKey    = 'id';
    protected $returnType     = AssetScanResult::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'asset_version_id',
        'scanner',
        'verdict',
        'findings',
        'scanned_at',
        'created_at',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'asset_version_id' => 'integer',
    ];
}
