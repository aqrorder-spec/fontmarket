<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Asset\Domain\Entities\Asset;

/**
 * CI4 persistence model for assets (PRD §10.2).
 *
 * - $allowedFields exhaustive (mass-assignment guard); id and timestamps
 *   are framework-managed and excluded.
 * - $returnType binds the pure domain entity through its static
 *   reconstruct() seam (CI4 4.7 DataConverter).
 * - useSoftDeletes = false: assets/history must persist (STR-007 version
 *   history is append-only; no row removal on this path).
 * - current_version_id has NO FK (circular dependency with
 *   asset_versions) — an application-enforced denormalized pointer; see
 *   the migration docblock.
 *
 * @covers STR-001 STR-007
 */
final class AssetsModel extends Model
{
    protected $table         = 'assets';
    protected $primaryKey    = 'id';
    protected $returnType     = Asset::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat     = 'datetime';
    protected $createdField   = 'created_at';
    protected $updatedField   = 'updated_at';

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id',
        'asset_class',
        'kind',
        'current_version_id',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'current_version_id' => '?integer',
    ];
}
