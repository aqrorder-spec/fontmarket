<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\License\Domain\Entities\LicenseSnapshot;

/**
 * CI4 persistence model for license_snapshots (LIC-003).
 *
 * - $allowedFields exhaustive (PRD §14.1 L3 mass-assignment guard); id is
 *   framework-managed.
 * - useTimestamps = false with created_at supplied EXPLICITLY by the
 *   repository (from the Clock seam): snapshots are write-once facts with
 *   a created_at column only (no updated_at — invariant 11; the 0900
 *   migration matches), so the repository keeps the write deterministic
 *   instead of relying on framework timestamp behavior for a table with
 *   no updated column.
 * - $returnType is the domain entity; the repository maps explicit
 *   query-builder rows via LicenseSnapshot::fromRow() itself.
 * - useSoftDeletes = false: purchase facts are never removed.
 *
 * @covers LIC-003
 */
final class LicenseSnapshotsModel extends Model
{
    protected $table         = 'license_snapshots';
    protected $primaryKey    = 'id';
    protected $returnType    = LicenseSnapshot::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'order_item_id',
        'license_option_id',
        'license_template_id',
        'terms_snapshot',
        'currency',
        'price_minor',
        'template_version',
        'created_at',
    ];

    /**
     * Read-side casts: identity/price columns as nullable integers; the
     * terms payload stays a raw JSON string for the domain to decode.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'order_item_id'       => '?integer',
        'license_option_id'   => '?integer',
        'license_template_id' => '?integer',
        'price_minor'         => '?integer',
    ];
}
